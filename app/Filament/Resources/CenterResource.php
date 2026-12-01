<?php

namespace App\Filament\Resources;

use App\Enums\Roles;
use App\Filament\Forms\Components\TranslatableFields;
use App\Filament\Resources\CenterResource\Pages\ListCenters;
use App\Models\Center;
use App\Models\City;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\CheckboxColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LaraZeus\SpatieTranslatable\Resources\Concerns\Translatable;

class CenterResource extends Resource
{
    use Translatable;

    protected static ?string $model = Center::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-building-office-2';

    protected static ?int $navigationSort = 4;

    public static function getNavigationLabel(): string
    {
        return __('general.labels.centers');
    }

    public static function getModelLabel(): string
    {
        return __('general.labels.center');
    }

    public static function getPluralModelLabel(): string
    {
        return __('general.labels.centers');
    }

    public static function canCreate(): bool
    {
        return auth()->user()?->role === Roles::GeneralAdmin();
    }

    public static function canViewAny(): bool
    {
        return self::canCreate() || (auth()->user()?->role === Roles::CityAdmin() && auth()->user()->city_id !== null);
    }

    public static function canView(Model $record): bool
    {
        return self::canCreate() || (self::canViewAny() && (string) $record->city_id === (string) auth()->user()->city_id);
    }

    public static function canEdit(Model $record): bool
    {
        return self::canCreate() && parent::canEdit($record);
    }

    public static function canDelete(Model $record): bool
    {
        return self::canCreate() && parent::canDelete($record);
    }

    public static function canDeleteAny(): bool
    {
        return self::canCreate() && parent::canDeleteAny();
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->when(! self::canCreate(), fn (Builder $query) => $query->where('city_id', auth()->user()?->city_id));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TranslatableFields::mainLocaleRequired(TextInput::make('name')->required()),
            TextInput::make('phone')->required(),
            TextInput::make('order')->integer()->required(),

            Select::make('city_id')
                ->relationship('city', 'name')
                ->required(),
            TextInput::make('address')->required()->columnSpanFull(),
            Section::make(__('general.labels.center_equipment'))
                ->schema([
                    TextInput::make('seat_capacity')
                        ->label(__('general.labels.seat_capacity'))
                        ->placeholder(__('general.labels.equipment_unknown'))
                        ->integer()
                        ->minValue(0)
                        ->maxValue(65535)
                        ->hiddenOn('view'),
                    View::make('filament.centers.capacity')
                        ->visibleOn('view')
                        ->viewData(fn (?Center $record): array => ['center' => $record?->loadMissing('rooms')]),
                    Select::make('internet_available')
                        ->label(__('general.labels.center_internet'))
                        ->placeholder(__('general.labels.equipment_unknown'))
                        ->options(self::availabilityOptions()),
                    View::make('filament.centers.rooms')
                        ->visibleOn('view')
                        ->columnSpanFull()
                        ->viewData(fn (?Center $record): array => ['rooms' => $record?->loadMissing('rooms')->rooms]),
                    Repeater::make('rooms')
                        ->label(__('general.center_rooms.title'))
                        ->relationship('rooms', fn (Builder $query) => $query->orderBy('is_rest_area')->orderBy('id'))
                        ->table([
                            TableColumn::make(__('general.center_rooms.name'))->markAsRequired(),
                            TableColumn::make(__('general.center_rooms.seat_capacity'))->markAsRequired(),
                            TableColumn::make(__('general.center_rooms.is_rest_area')),
                        ])
                        ->schema([
                            TextInput::make('name')
                                ->required()
                                ->maxLength(255)
                                ->distinct(),
                            TextInput::make('seat_capacity')
                                ->required()
                                ->integer()
                                ->minValue(0)
                                ->maxValue(65535),
                            Toggle::make('is_rest_area')
                                ->default(false),
                        ])
                        ->defaultItems(0)
                        ->reorderable(false)
                        ->addActionLabel(__('general.center_rooms.add'))
                        ->hiddenOn('view')
                        ->columnSpanFull(),
                    ...self::equipmentFields('micromotor_count', 'mecrator'),
                    ...self::equipmentFields('drafting_table_count', 'drawer'),
                    ...self::equipmentFields('hama_count', 'hama_equipment'),
                ])
                ->columns(2)
                ->columnSpanFull(),
        ]);
    }

    private static function equipmentFields(string $field, string $label): array
    {
        $availability = $field.'_available';

        return [
            Select::make($availability)
                ->label(__('general.labels.'.$label))
                ->placeholder(__('general.labels.equipment_unknown'))
                ->options(self::availabilityOptions())
                ->afterStateHydrated(function (Select $component, ?Center $record) use ($field): void {
                    $count = $record?->getAttribute($field);
                    $component->state($count === null ? null : ((int) $count > 0 ? '1' : '0'));
                })
                ->live()
                ->dehydrated(false),
            TextInput::make($field)
                ->label(__('general.labels.equipment_count'))
                ->integer()
                ->minValue(fn (Get $get): int => (string) $get($availability) === '1' ? 1 : 0)
                ->maxValue(65535)
                ->visible(fn (Get $get): bool => (string) $get($availability) === '1')
                ->required(fn (Get $get): bool => (string) $get($availability) === '1')
                ->dehydratedWhenHidden()
                ->dehydrateStateUsing(fn (Get $get, mixed $state): ?int => match ((string) $get($availability)) {
                    '1' => (int) $state,
                    '0' => 0,
                    default => null,
                }),
        ];
    }

    private static function availabilityOptions(): array
    {
        return [
            '1' => __('general.labels.equipment_available'),
            '0' => __('general.labels.equipment_unavailable'),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->orderByDesc('is_active')->orderBy('order')->orderBy('city_id'))
            ->columns([
                TextColumn::make('name')->sortable()->searchable(),
                TextColumn::make('city.name')->sortable()->searchable(),
                TextColumn::make('order')->sortable(),
                TextColumn::make('phone'),
                TextColumn::make('entries_count')->counts('entries')->label(__('general.labels.total_entries_count'))->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('users_count')->counts('users')->label(__('general.labels.employees_count'))->sortable()->toggleable(isToggledHiddenByDefault: true),
                CheckboxColumn::make('is_active')->disabled(fn (Center $record): bool => ! self::canEdit($record)), TextColumn::make('address')->sortable()->searchable()->toggleable(isToggledHiddenByDefault: true)])
            ->filters([
                SelectFilter::make('city_id')
                    ->label(__('general.labels.filter_by_city'))
                    ->options(fn () => City::query()->when(! self::canCreate(), fn (Builder $query) => $query->whereKey(auth()->user()->city_id))->get()->pluck('name', 'id'))
                    ->visible(fn (): bool => self::canCreate())
                    ->searchable(),
            ])
            ->recordActions([ActionGroup::make([ViewAction::make(), EditAction::make()->hidden(fn () => auth()->user()->role === Roles::Observer()), DeleteAction::make()->hidden(fn () => auth()->user()->role === Roles::Observer())])->icon('heroicon-m-ellipsis-horizontal')])
            ->toolbarActions([BulkActionGroup::make([DeleteBulkAction::make()->hidden(fn () => auth()->user()->role === Roles::Observer())])->hidden(fn () => auth()->user()->role === Roles::Observer())]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCenters::route('/'),

        ];
    }
}
