<?php

namespace App\Filament\Resources;

use App\Enums\InventoryCategory;
use App\Enums\InventoryUnit;
use App\Enums\Roles;
use App\Enums\UserPermission;
use App\Filament\Concerns\AuthorizesThroughCanMethods;
use App\Filament\Resources\InventoryItemResource\Pages\CreateInventoryItem;
use App\Filament\Resources\InventoryItemResource\Pages\EditInventoryItem;
use App\Filament\Resources\InventoryItemResource\Pages\ListInventoryItems;
use App\Filament\Resources\InventoryItemResource\RelationManagers\MovementsRelationManager;
use App\Models\InventoryItem;
use App\Models\Service;
use App\Support\FinanceAccess;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\ValidationException;

class InventoryItemResource extends Resource
{
    use AuthorizesThroughCanMethods;

    protected static ?string $model = InventoryItem::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-archive-box';

    protected static string|\UnitEnum|null $navigationGroup = 'النظام المالي';

    public static function getNavigationLabel(): string
    {
        return __('inventory.items');
    }

    public static function getPluralLabel(): string
    {
        return __('inventory.items');
    }

    public static function getModelLabel(): string
    {
        return __('inventory.item');
    }

    public static function getEloquentQuery(): Builder
    {
        $user = Auth::user();
        $query = parent::getEloquentQuery();

        return match (true) {
            $user->role === Roles::GeneralAdmin(),
            $user->role === Roles::Observer() => $query,

            $user->role === Roles::CityAdmin() => $query->whereHas(
                'center',
                fn ($q) => $q->where('city_id', $user->city_id)
            ),

            $user->role === Roles::CenterAdmin(),
            $user->role === Roles::Cashier() => $query->where('center_id', $user->center_id),

            default => $query->whereRaw('1 = 0'),
        };
    }

    /**
     * SQL constraint on the current stock (sum of signed movements):
     * 'out' = none left, 'below' = some left but at or under the threshold,
     * 'in' = above the threshold, 'low' = 'out' or 'below' combined.
     * Raw SQL bypasses the automatic table prefixing, so prefix the names explicitly.
     */
    protected static function applyStockStatusConstraint(Builder $query, string $status): Builder
    {
        $prefix = DB::getTablePrefix();
        $stock = "(select coalesce(sum(m.quantity), 0) from {$prefix}stock_movements m where m.inventory_item_id = {$prefix}inventory_items.id)";
        $threshold = "{$prefix}inventory_items.min_stock_threshold";

        return match ($status) {
            'out' => $query->whereRaw("{$stock} <= 0"),
            'below' => $query->whereRaw("{$stock} > 0 and {$stock} <= {$threshold}"),
            'in' => $query->whereRaw("{$stock} > {$threshold}"),
            default => $query->whereRaw("{$stock} <= {$threshold}"),
        };
    }

    public static function getNavigationBadge(): ?string
    {
        $count = static::applyStockStatusConstraint(
            static::getEloquentQuery()->where('is_active', true),
            'low'
        )->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function form(Schema $schema): Schema
    {
        $user = Auth::user();
        $isGeneralAdmin = $user->role === Roles::GeneralAdmin();

        return $schema
            ->components([
                Section::make()
                    ->schema([
                        TextInput::make('name')
                            ->label(__('inventory.fields.name'))
                            ->required()
                            ->maxLength(255)
                            // A second item with the same name would split its stock in two.
                            ->rule(fn (Get $get, ?InventoryItem $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $record): void {
                                // Items that already share a name stay editable as long as the name is kept.
                                if ($record !== null && InventoryCategory::normalize($record->name) === InventoryCategory::normalize($value)) {
                                    return;
                                }

                                $centerId = (int) ($record?->center_id ?? $get('center_id') ?? Auth::user()->center_id);
                                $existing = InventoryItem::findByName($centerId, (string) $value, $record?->id);

                                if ($existing !== null) {
                                    $fail(__($existing->is_active
                                        ? 'inventory.validation.name_taken'
                                        : 'inventory.validation.name_taken_inactive', ['name' => $existing->name]));
                                }
                            }),

                        // A fixed list for every center: never typed by hand.
                        Select::make('category')
                            ->label(__('inventory.fields.category'))
                            ->options(InventoryCategory::options())
                            ->in(InventoryCategory::values())
                            ->required(),

                        // Stationery sold as a service: each sale of it takes from this item.
                        Select::make('service_id')
                            ->label(__('inventory.fields.service'))
                            ->helperText(__('inventory.helpers.service'))
                            ->options(fn (): array => Service::query()
                                ->where('is_active', true)
                                ->where('reference_column_name', 'stationary')
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->all())
                            ->searchable()
                            ->unique(modifyRuleUsing: fn (Unique $rule, Get $get, ?InventoryItem $record): Unique => $rule
                                ->where('center_id', $record?->center_id ?? $get('center_id') ?? Auth::user()->center_id))
                            ->validationMessages(['unique' => __('inventory.validation.service_taken')]),

                        Select::make('center_id')
                            ->label(__('inventory.fields.center'))
                            ->relationship('center', 'name', fn ($query) => FinanceAccess::centerQuery(Auth::user()))
                            ->searchable()
                            ->preload()
                            ->required()
                            // Stock movements reference the item's center: moving
                            // an item between centers would desync them.
                            ->disabledOn('edit')
                            ->visible($isGeneralAdmin || Auth::user()->role === Roles::CityAdmin()),

                        TextInput::make('supplier')
                            ->label(__('inventory.fields.supplier'))
                            ->maxLength(255),

                        DatePicker::make('last_purchase_date')
                            ->label(__('inventory.fields.last_purchase_date')),

                        Toggle::make('is_active')
                            ->label(__('inventory.fields.is_active'))
                            ->default(true),
                    ])->columns(2),

                Section::make(__('inventory.sections.units'))
                    ->description(__('inventory.sections.units_hint'))
                    ->schema([
                        Select::make('unit')
                            ->label(__('inventory.fields.sale_unit'))
                            ->options(InventoryUnit::options())
                            ->default(InventoryUnit::default()->value)
                            ->required()
                            ->live(),

                        Select::make('purchase_unit')
                            ->label(__('inventory.fields.purchase_unit'))
                            ->options(fn (Get $get) => collect(InventoryUnit::options())
                                ->except(static::unitValue($get('unit')))
                                ->all())
                            ->placeholder(__('inventory.helpers.same_as_sale_unit'))
                            ->live()
                            // Start the count empty instead of the "no pack" value 1.
                            ->afterStateUpdated(function (Get $get, Set $set): void {
                                if ((int) $get('units_per_purchase') < 2) {
                                    $set('units_per_purchase', null);
                                }
                            })
                            // Buying in the selling unit is the same as no pack.
                            ->dehydrateStateUsing(fn ($state, Get $get) => static::hasPack($get) ? static::unitValue($state) : null),

                        TextInput::make('units_per_purchase')
                            ->label(fn (Get $get) => __('inventory.fields.units_per_purchase', [
                                'unit' => static::unitLabel($get('unit')),
                                'pack' => static::unitLabel($get('purchase_unit')),
                            ]))
                            ->numeric()
                            ->integer()
                            // Only when there is a pack: the hidden field keeps 1 otherwise.
                            ->minValue(fn (Get $get) => static::hasPack($get) ? 2 : null)
                            ->default(1)
                            ->suffix(fn (Get $get) => static::unitLabel($get('unit')))
                            ->required(fn (Get $get) => static::hasPack($get))
                            ->visible(fn (Get $get) => static::hasPack($get))
                            ->live(debounce: 400)
                            ->dehydratedWhenHidden()
                            ->dehydrateStateUsing(fn ($state, Get $get) => static::hasPack($get) ? max(1, (int) $state) : 1),

                        Callout::make(fn (Get $get) => static::hasPack($get)
                            ? __('inventory.helpers.pack_summary', [
                                'pack' => static::unitLabel($get('purchase_unit')),
                                'count' => (int) $get('units_per_purchase'),
                                'unit' => static::unitLabel($get('unit')),
                            ])
                            : __('inventory.helpers.no_pack_summary', [
                                'unit' => static::unitLabel($get('unit')),
                            ]))
                            ->description(__('inventory.helpers.stock_in_sale_unit'))
                            ->info()
                            ->columnSpanFull(),
                    ])->columns(3),

                Section::make(__('inventory.sections.prices'))
                    ->schema([
                        TextInput::make('purchase_cost')
                            ->label(fn (Get $get) => __('inventory.fields.purchase_cost_per', ['unit' => static::unitLabel($get('unit'))]))
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->default(0)
                            ->suffix('SYP')
                            ->live(debounce: 400)
                            ->helperText(fn (Get $get) => static::hasPack($get)
                                ? __('inventory.helpers.pack_cost', [
                                    'pack' => static::unitLabel($get('purchase_unit')),
                                    'cost' => number_format((int) $get('purchase_cost') * max(1, (int) $get('units_per_purchase'))),
                                ])
                                : __('inventory.helpers.old_currency')),

                        TextInput::make('sale_price')
                            ->label(fn (Get $get) => __('inventory.fields.sale_price_per', ['unit' => static::unitLabel($get('unit'))]))
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->default(0)
                            ->suffix('SYP')
                            ->helperText(__('inventory.helpers.old_currency')),

                        TextInput::make('min_stock_threshold')
                            ->label(fn (Get $get) => __('inventory.fields.min_stock_threshold_in', ['unit' => static::unitLabel($get('unit'))]))
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->default(0)
                            ->required(),
                    ])->columns(3),

                static::openingPurchaseSection(),
            ]);
    }

    /** Select state may hold the enum (when filled from the model) or its value. */
    protected static function unitValue(mixed $unit): ?string
    {
        if ($unit instanceof InventoryUnit) {
            return $unit->value;
        }

        return filled($unit) ? (string) $unit : null;
    }

    protected static function unitLabel(mixed $unit): string
    {
        $value = static::unitValue($unit);

        return $value !== null && ($case = InventoryUnit::tryFrom($value)) !== null ? $case->label() : '';
    }

    public static function buysByPack(Get $get, InventoryItem $item): bool
    {
        return $item->hasPurchasePack() && ($get('buy_by') ?? 'pack') === 'pack';
    }

    /** The amount field holds either the line total or the price of one unit/pack. */
    public static function purchaseTotal(int $amount, int $count, string $priceMode): int
    {
        return $priceMode === 'each' ? $amount * $count : $amount;
    }

    /** Summary for the purchase window, read from its own fields. */
    public static function purchaseSummary(Get $get, InventoryItem $item): string
    {
        $byPack = static::buysByPack($get, $item);

        return static::purchaseSummaryText(
            $item,
            (int) $get('quantity'),
            $byPack,
            $byPack ? (int) $get('units_per_pack') : 1,
            (int) $get('cost'),
            $get('price_mode') ?? 'total',
        );
    }

    /** "= 60 قطعة · سعر العلبة: 1,000 · كلفة القطعة ≈ 33 · الإجمالي: 2,000" */
    public static function purchaseSummaryText(InventoryItem $item, int $count, bool $byPack, int $perPack, int $amount, string $priceMode): string
    {
        $count = max(0, $count);
        $perPack = $byPack ? max(1, $perPack) : 1;
        $units = $count * $perPack;
        $total = static::purchaseTotal($amount, $count, $priceMode);

        $parts = [__('inventory.summary.units', ['count' => number_format($units), 'unit' => $item->unit->label()])];

        if ($total > 0 && $count > 0) {
            if ($byPack) {
                $parts[] = __('inventory.summary.pack_price', [
                    'pack' => $item->purchase_unit->label(),
                    'price' => number_format((int) round($total / $count)),
                ]);
            }

            $parts[] = __('inventory.summary.unit_cost', [
                'unit' => $item->unit->label(),
                'price' => number_format((int) round($total / max(1, $units))),
            ]);
            $parts[] = __('inventory.summary.total', ['total' => number_format($total)]);
        }

        return implode(' · ', $parts);
    }

    /**
     * An unsaved item built from the create form, so the "bought now" section
     * can reuse the same pack logic and summary as the purchase window.
     */
    protected static function draftItem(Get $get): InventoryItem
    {
        $hasPack = static::hasPack($get);

        return new InventoryItem([
            'unit' => static::unitValue($get('unit')) ?? InventoryUnit::default()->value,
            'purchase_unit' => $hasPack ? static::unitValue($get('purchase_unit')) : null,
            'units_per_purchase' => $hasPack ? max(1, (int) $get('units_per_purchase')) : 1,
        ]);
    }

    protected static function openingByPack(Get $get): bool
    {
        return static::draftItem($get)->hasPurchasePack() && ($get('opening_buy_by') ?? 'pack') === 'pack';
    }

    protected static function openingUnitLabel(Get $get): string
    {
        $item = static::draftItem($get);

        return static::openingByPack($get) ? $item->purchase_unit->label() : $item->unit->label();
    }

    /** Create page only: record the first purchase together with the new item. */
    protected static function openingPurchaseSection(): Section
    {
        return Section::make(__('inventory.sections.opening'))
            ->description(__('inventory.sections.opening_hint'))
            ->visible(fn (string $operation): bool => $operation === 'create' && static::canRecordPurchase())
            ->schema([
                ToggleButtons::make('opening_buy_by')
                    ->label(__('inventory.fields.buy_by'))
                    ->options(function (Get $get): array {
                        $item = static::draftItem($get);

                        return $item->hasPurchasePack() ? [
                            'pack' => __('inventory.helpers.pack_short', [
                                'pack' => $item->purchase_unit->label(),
                                'count' => $item->units_per_purchase,
                                'unit' => $item->unit->label(),
                            ]),
                            'unit' => $item->unit->label(),
                        ] : [];
                    })
                    ->default('pack')
                    ->inline()
                    ->live()
                    ->visible(fn (Get $get) => static::draftItem($get)->hasPurchasePack())
                    ->columnSpanFull(),

                TextInput::make('opening_quantity')
                    ->label(fn (Get $get) => __('inventory.fields.quantity_in', ['unit' => static::openingUnitLabel($get)]))
                    ->numeric()
                    ->integer()
                    ->minValue(1)
                    ->live(debounce: 400),

                ToggleButtons::make('opening_price_mode')
                    ->label(__('inventory.fields.price_mode'))
                    ->options(fn (Get $get) => [
                        'total' => __('inventory.fields.total_cost'),
                        'each' => __('inventory.fields.price_each', ['unit' => static::openingUnitLabel($get)]),
                    ])
                    ->default('total')
                    ->inline()
                    ->live(),

                TextInput::make('opening_cost')
                    ->label(fn (Get $get) => $get('opening_price_mode') === 'each'
                        ? __('inventory.fields.price_each', ['unit' => static::openingUnitLabel($get)])
                        : __('inventory.fields.total_cost'))
                    ->numeric()
                    ->integer()
                    ->minValue(0)
                    ->suffix('SYP')
                    ->live(debounce: 400)
                    ->required(fn (Get $get) => (int) $get('opening_quantity') > 0),

                Callout::make(function (Get $get): string {
                    $item = static::draftItem($get);

                    return static::purchaseSummaryText(
                        $item,
                        (int) $get('opening_quantity'),
                        static::openingByPack($get),
                        $item->units_per_purchase,
                        (int) $get('opening_cost'),
                        $get('opening_price_mode') ?? 'total',
                    );
                })
                    ->info()
                    ->visible(fn (Get $get) => (int) $get('opening_quantity') > 0)
                    ->columnSpanFull(),
            ])->columns(3);
    }

    /** Same permission as the purchase window, for the create page's «bought now» section too. */
    public static function canRecordPurchase(): bool
    {
        return FinanceAccess::permits(UserPermission::RecordInventoryPurchase);
    }

    /** The «إضافة شراء» window: on each table row and on the item's edit page. */
    public static function purchaseAction(): Action
    {
        return Action::make('addPurchase')
            ->label(__('inventory.actions.add_purchase'))
            ->icon('heroicon-o-arrow-down-tray')
            ->color('success')
            ->visible(fn (): bool => static::canRecordPurchase())
            ->modalHeading(__('inventory.actions.add_purchase'))
            ->modalDescription(fn (InventoryItem $record) => $record->name)
            ->schema(fn (InventoryItem $record) => [
                ToggleButtons::make('buy_by')
                    ->label(__('inventory.fields.buy_by'))
                    ->options([
                        'pack' => __('inventory.helpers.pack_short', [
                            'pack' => $record->purchase_unit?->label(),
                            'count' => $record->units_per_purchase,
                            'unit' => $record->unit->label(),
                        ]),
                        'unit' => $record->unit->label(),
                    ])
                    ->default('pack')
                    ->inline()
                    ->live()
                    ->visible($record->hasPurchasePack()),

                TextInput::make('quantity')
                    ->label(fn (Get $get) => __('inventory.fields.quantity_in', [
                        'unit' => static::buysByPack($get, $record) ? $record->purchase_unit->label() : $record->unit->label(),
                    ]))
                    ->numeric()
                    ->integer()
                    ->minValue(1)
                    ->live(debounce: 400)
                    ->required(),

                TextInput::make('units_per_pack')
                    ->label(__('inventory.fields.units_per_purchase', [
                        'unit' => $record->unit->label(),
                        'pack' => $record->purchase_unit?->label(),
                    ]))
                    ->numeric()
                    ->integer()
                    ->minValue(1)
                    ->default($record->units_per_purchase)
                    ->suffix($record->unit->label())
                    ->helperText(__('inventory.helpers.units_per_pack_once'))
                    ->live(debounce: 400)
                    ->visible(fn (Get $get) => static::buysByPack($get, $record))
                    ->required(fn (Get $get) => static::buysByPack($get, $record)),

                ToggleButtons::make('price_mode')
                    ->label(__('inventory.fields.price_mode'))
                    ->options(fn (Get $get) => [
                        'total' => __('inventory.fields.total_cost'),
                        'each' => __('inventory.fields.price_each', [
                            'unit' => static::buysByPack($get, $record) ? $record->purchase_unit->label() : $record->unit->label(),
                        ]),
                    ])
                    ->default('total')
                    ->inline()
                    ->live(),

                TextInput::make('cost')
                    ->label(fn (Get $get) => $get('price_mode') === 'each'
                        ? __('inventory.fields.price_each', [
                            'unit' => static::buysByPack($get, $record) ? $record->purchase_unit->label() : $record->unit->label(),
                        ])
                        : __('inventory.fields.total_cost'))
                    ->numeric()
                    ->integer()
                    ->minValue(0)
                    ->suffix('SYP')
                    ->helperText(__('inventory.helpers.old_currency'))
                    ->live(debounce: 400)
                    ->required(),

                Callout::make(fn (Get $get) => static::purchaseSummary($get, $record))
                    ->info()
                    ->visible(fn (Get $get) => (int) $get('quantity') > 0),

                TextInput::make('supplier')
                    ->label(__('inventory.fields.supplier'))
                    ->maxLength(255)
                    ->default($record->supplier),

                Textarea::make('note')
                    ->label(__('inventory.fields.note'))
                    ->maxLength(500),
            ])
            ->action(function (array $data, InventoryItem $record, Action $action): void {
                try {
                    $line = $record->purchaseLine(
                        count: (int) $data['quantity'],
                        byPack: $record->hasPurchasePack() && ($data['buy_by'] ?? 'pack') === 'pack',
                        unitsPerPack: isset($data['units_per_pack']) ? (int) $data['units_per_pack'] : null,
                    );

                    $record->recordPurchase(
                        quantity: $line['quantity'],
                        cost: static::purchaseTotal((int) $data['cost'], (int) $data['quantity'], $data['price_mode'] ?? 'total'),
                        supplier: $data['supplier'] ?? null,
                        note: $data['note'] ?? null,
                        userId: Auth::id(),
                        packQuantity: $line['pack_quantity'],
                        unitsPerPack: $line['units_per_pack'],
                    );
                } catch (ValidationException $e) {
                    Notification::make()
                        ->danger()
                        ->title(collect($e->errors())->flatten()->first())
                        ->send();

                    $action->halt();
                }

                Notification::make()
                    ->success()
                    ->title(__('inventory.messages.purchase_recorded'))
                    ->send();
            });
    }

    protected static function hasPack(Get $get): bool
    {
        $pack = static::unitValue($get('purchase_unit'));

        return $pack !== null && $pack !== static::unitValue($get('unit'));
    }

    public static function table(Table $table): Table
    {
        $user = Auth::user();
        $isGeneralAdmin = $user->role === Roles::GeneralAdmin();
        $isCityAdmin = $user->role === Roles::CityAdmin();

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->withSum('movements as stock_sum', 'quantity')
                ->with('center'))
            ->columns([
                TextColumn::make('name')
                    ->label(__('inventory.fields.name'))
                    ->sortable()
                    ->searchable()
                    ->toggleable(),

                TextColumn::make('category')
                    ->label(__('inventory.fields.category'))
                    ->sortable()
                    ->searchable()
                    ->placeholder('-')
                    ->toggleable(),

                TextColumn::make('unit')
                    ->label(__('inventory.fields.unit'))
                    ->formatStateUsing(fn (InventoryUnit $state) => $state->label())
                    ->description(fn (InventoryItem $record) => $record->hasPurchasePack()
                        ? __('inventory.helpers.pack_short', [
                            'pack' => $record->purchase_unit->label(),
                            'count' => $record->units_per_purchase,
                            'unit' => $record->unit->label(),
                        ])
                        : null)
                    ->badge()
                    ->color('info')
                    ->toggleable(),

                TextColumn::make('sale_price')
                    ->label(__('inventory.fields.sale_price'))
                    ->suffix(' SYP')
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('purchase_cost')
                    ->label(__('inventory.fields.purchase_cost'))
                    ->suffix(' SYP')
                    ->description(fn (InventoryItem $record) => $record->hasPurchasePack()
                        ? __('inventory.helpers.pack_cost', [
                            'pack' => $record->purchase_unit->label(),
                            'cost' => number_format($record->purchase_cost * $record->units_per_purchase),
                        ])
                        : null)
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('stock_sum')
                    ->label(__('inventory.fields.current_stock'))
                    ->state(fn (InventoryItem $record) => (int) ($record->stock_sum ?? 0))
                    ->formatStateUsing(fn (int $state, InventoryItem $record) => $state.' '.$record->unit->label())
                    ->description(fn (InventoryItem $record) => $record->stockInPacks((int) ($record->stock_sum ?? 0)))
                    ->badge()
                    ->color(function (InventoryItem $record) {
                        $stock = (int) ($record->stock_sum ?? 0);

                        return match (true) {
                            $stock <= 0 => 'gray',
                            $stock <= $record->min_stock_threshold => 'danger',
                            default => 'success',
                        };
                    })
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('min_stock_threshold')
                    ->label(__('inventory.fields.min_stock_threshold'))
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('supplier')
                    ->label(__('inventory.fields.supplier'))
                    ->searchable()
                    ->placeholder('-')
                    ->toggleable(),

                TextColumn::make('last_purchase_date')
                    ->label(__('inventory.fields.last_purchase_date'))
                    ->date('Y-m-d')
                    ->sortable()
                    ->placeholder('-')
                    ->toggleable(),

                TextColumn::make('center.name')
                    ->label(__('inventory.fields.center'))
                    ->sortable()
                    ->visible($isGeneralAdmin || $isCityAdmin)
                    ->toggleable(),

                IconColumn::make('is_active')
                    ->label(__('inventory.fields.is_active'))
                    ->boolean()
                    ->trueIcon('heroicon-o-check-circle')
                    ->falseIcon('heroicon-o-x-circle')
                    ->sortable()
                    ->toggleable(),
            ])
            ->filtersLayout(FiltersLayout::Modal)
            ->filtersFormColumns(3)
            ->filters([
                SelectFilter::make('center_id')
                    ->label(__('inventory.fields.center'))
                    ->relationship(
                        'center',
                        'name',
                        fn ($query) => $isCityAdmin ? $query->where('city_id', $user->city_id) : $query
                    )
                    ->searchable()
                    ->multiple()
                    ->preload()
                    ->visible($isGeneralAdmin || $isCityAdmin)
                    ->columnSpan(1),

                SelectFilter::make('category')
                    ->label(__('inventory.filters.category'))
                    ->options(InventoryCategory::options())
                    ->searchable()
                    ->columnSpan(1),

                SelectFilter::make('unit')
                    ->label(__('inventory.filters.unit'))
                    ->options(InventoryUnit::options())
                    ->columnSpan(1),

                TernaryFilter::make('is_active')
                    ->label(__('inventory.fields.is_active'))
                    ->placeholder(__('inventory.filters.all'))
                    ->trueLabel(__('inventory.filters.active'))
                    ->falseLabel(__('inventory.filters.inactive'))
                    ->columnSpan(1),

                SelectFilter::make('stock_status')
                    ->label(__('inventory.filters.stock_status'))
                    ->options([
                        'below' => __('inventory.filters.below_threshold'),
                        'in' => __('inventory.filters.in_stock'),
                        'out' => __('inventory.filters.out_of_stock'),
                    ])
                    ->query(function (Builder $query, array $data) {
                        return filled($data['value'] ?? null)
                            ? static::applyStockStatusConstraint($query, $data['value'])
                            : $query;
                    })
                    ->columnSpan(1),
            ])
            ->recordActions([
                static::purchaseAction(),

                Action::make('adjustStock')
                    ->label(__('inventory.actions.adjustment'))
                    ->icon('heroicon-o-adjustments-horizontal')
                    ->color('warning')
                    ->visible(fn (): bool => FinanceAccess::permits(UserPermission::AdjustInventory))
                    ->modalHeading(__('inventory.actions.adjustment'))
                    ->schema([
                        TextInput::make('counted_quantity')
                            ->label(__('inventory.fields.counted_quantity'))
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->helperText(__('inventory.helpers.counted_quantity'))
                            ->required(),

                        Textarea::make('note')
                            ->label(__('inventory.fields.note'))
                            ->maxLength(500)
                            ->required(),
                    ])
                    ->action(function (array $data, InventoryItem $record): void {
                        try {
                            $movement = $record->recordCountAdjustment(
                                countedQuantity: (int) $data['counted_quantity'],
                                note: $data['note'],
                                userId: Auth::id(),
                            );
                        } catch (ValidationException $e) {
                            Notification::make()
                                ->danger()
                                ->title(collect($e->errors())->flatten()->first())
                                ->send();

                            return;
                        }

                        if ($movement === null) {
                            Notification::make()
                                ->warning()
                                ->title(__('inventory.messages.adjustment_no_difference'))
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->success()
                            ->title(__('inventory.messages.adjustment_recorded'))
                            ->send();
                    }),

                EditAction::make(),

                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            MovementsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInventoryItems::route('/'),
            'create' => CreateInventoryItem::route('/create'),
            'edit' => EditInventoryItem::route('/{record}/edit'),
        ];
    }

    public static function canViewAny(): bool
    {
        return FinanceAccess::permits(UserPermission::ViewInventory);
    }

    public static function canCreate(): bool
    {
        return FinanceAccess::permits(UserPermission::CreateInventoryItem);
    }

    public static function canEdit($record): bool
    {
        return FinanceAccess::permits(UserPermission::EditInventoryItem);
    }

    public static function canDelete($record): bool
    {
        return FinanceAccess::permits(UserPermission::DeleteInventoryItem);
    }

    public static function canDeleteAny(): bool
    {
        return FinanceAccess::permits(UserPermission::DeleteInventoryItem);
    }
}
