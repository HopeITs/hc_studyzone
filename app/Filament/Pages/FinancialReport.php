<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Enums\Roles;
use App\Enums\UserPermission;
use App\Filament\Resources\EntryResource;
use App\Models\Center;
use App\Services\FinanceReportService;
use App\Support\FinanceAccess;
use App\Support\FinanceDisplay;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\WithPagination;

/**
 * The financial report, laid out like the old Java "أرشيف المواد" report the
 * team is used to: headline totals, then what was sold grouped by type with
 * quantities, then the expenses. It never shows a student's name.
 */
class FinancialReport extends Page
{
    use InteractsWithActions;
    use InteractsWithForms;
    use WithPagination;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-chart-bar';

    protected static string|\UnitEnum|null $navigationGroup = 'النظام المالي';

    protected static ?string $slug = 'financial-report';

    protected static ?int $navigationSort = 90;

    protected string $view = 'filament.pages.financial-report';

    public ?array $data = [
        'from' => null,
        'to' => null,
        'center_ids' => [],
    ];

    /** Per-request caches so Blade can reference totals/rows repeatedly without re-querying. */
    protected ?array $cachedTotals = null;

    protected ?array $cachedArchive = null;

    protected ?LengthAwarePaginator $cachedRows = null;

    /** @var array<int, string>|null */
    protected ?array $cachedCenterNames = null;

    public static function getNavigationLabel(): string
    {
        return __('reports.financial.title');
    }

    public function getTitle(): string
    {
        return __('reports.financial.title');
    }

    public static function canAccess(): bool
    {
        return FinanceAccess::permits(UserPermission::ViewFinancialReport);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function mount(): void
    {
        $this->form->fill($this->defaultFilterValues());
    }

    /** Today by default: the report is read at the end of the day. */
    protected function defaultFilterValues(): array
    {
        return [
            'from' => now()->toDateString(),
            'to' => now()->toDateString(),
            'center_ids' => [],
        ];
    }

    public function form(Schema $schema): Schema
    {
        $user = Auth::user();
        // Center-bound roles always report on their own center.
        $isCenterAdmin = in_array($user->role, [Roles::CenterAdmin(), Roles::Cashier()], true);
        $isCityAdmin = $user->role === Roles::CityAdmin();

        return $schema
            ->components([
                Section::make()
                    ->schema([
                        DatePicker::make('from')
                            ->label(__('reports.filters.from'))
                            ->live()
                            ->required()
                            ->columnSpan(1),

                        DatePicker::make('to')
                            ->label(__('reports.filters.to'))
                            ->live()
                            ->required()
                            ->columnSpan(1),

                        Select::make('center_ids')
                            ->label(__('reports.filters.center'))
                            ->options(fn () => $this->centerOptions())
                            ->multiple()
                            ->searchable()
                            ->placeholder($isCityAdmin
                                ? __('reports.filters.all_city_centers')
                                : __('reports.filters.all_centers'))
                            ->live()
                            ->hidden($isCenterAdmin)
                            ->default([])
                            ->columnSpan(1),
                    ])
                    ->columns(3),
            ])
            ->statePath('data');
    }

    /** Reset pagination whenever any filter changes. */
    public function updated(string $property): void
    {
        if (str_starts_with($property, 'data.')) {
            $this->resetPage();
        }
    }

    /**
     * Center options the current user may pick from.
     *
     * @return Collection<int|string, mixed>
     */
    protected function centerOptions(): Collection
    {
        $user = Auth::user();

        if ($user->role === Roles::CityAdmin()) {
            return Center::query()
                ->where('city_id', $user->city_id)
                ->orderBy('order')
                ->pluck('name', 'id');
        }

        if ($user->role === Roles::CenterAdmin()) {
            return Center::query()
                ->where('id', $user->center_id)
                ->pluck('name', 'id');
        }

        // GeneralAdmin / Observer: all centers (empty selection = all).
        return Center::query()->orderBy('order')->pluck('name', 'id');
    }

    /**
     * The center ids this user is allowed to see. Null means unrestricted (all centers).
     *
     * @return array<int, int>|null
     */
    protected static function allowedCenterIds(): ?array
    {
        $user = Auth::user();

        return match (true) {
            $user->role === Roles::GeneralAdmin(),
            $user->role === Roles::Observer() => null,

            $user->role === Roles::CityAdmin() => Center::query()
                ->where('city_id', $user->city_id)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all(),

            $user->role === Roles::CenterAdmin(),
            $user->role === Roles::Cashier() => [(int) $user->center_id],

            default => [],
        };
    }

    /**
     * The picked centers clamped to what the current user may see. Empty means
     * all centers for an unrestricted user, and all of the user's own centers
     * otherwise — never all centers.
     *
     * @param  array<int, mixed>  $selected
     * @return array<int, int>
     */
    public static function clampCenterIds(array $selected): array
    {
        $selected = collect($selected)
            ->filter(fn ($id) => $id !== null && $id !== '')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $allowed = static::allowedCenterIds();

        if ($allowed === null) {
            return $selected;
        }

        $centerIds = array_values(array_intersect($selected, $allowed));

        return $centerIds === [] ? $allowed : $centerIds;
    }

    /**
     * Filters for FinanceReportService, with center_ids clamped server-side
     * to the user's allowed set regardless of what the form submitted.
     */
    protected function filters(): array
    {
        $state = $this->data ?? [];

        return [
            'from' => ($state['from'] ?? null) ?: null,
            'to' => ($state['to'] ?? null) ?: null,
            'center_ids' => static::clampCenterIds((array) ($state['center_ids'] ?? [])),
            'movement' => 'all',
            'category' => null,
        ];
    }

    /** @return array{income: int, expenses: int, net: int} */
    public function getTotalsProperty(): array
    {
        return $this->cachedTotals ??= app(FinanceReportService::class)->unifiedTotals($this->filters());
    }

    /** @return array<string, mixed> see FinanceReportService::materialsArchive() */
    public function getArchiveProperty(): array
    {
        return $this->cachedArchive ??= app(FinanceReportService::class)->materialsArchive($this->filters());
    }

    /** The expenses of the period, for matching against the manager's receipts. */
    public function getRowsProperty(): LengthAwarePaginator
    {
        return $this->cachedRows ??= app(FinanceReportService::class)
            ->unifiedRows(['movement' => 'expenses'] + $this->filters());
    }

    /**
     * Center id => name for every center referenced by the current page of rows
     * or by the active filter, resolved with a single query.
     *
     * @return array<int, string>
     */
    public function getCenterNamesProperty(): array
    {
        if ($this->cachedCenterNames !== null) {
            return $this->cachedCenterNames;
        }

        $ids = collect($this->rows->items())
            ->pluck('center_id')
            ->merge($this->filters()['center_ids'])
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        return $this->cachedCenterNames = ($ids->isEmpty()
            ? []
            : Center::query()->whereIn('id', $ids)->pluck('name', 'id')->all());
    }

    /** Human label of the centers covered by the active filter, for the print header. */
    public function filteredCentersLabel(): string
    {
        $user = Auth::user();
        $selectionEmpty = collect((array) ($this->data['center_ids'] ?? []))->filter()->isEmpty();

        if ($selectionEmpty && $user->role !== Roles::CenterAdmin()) {
            return $user->role === Roles::CityAdmin()
                ? __('reports.filters.all_city_centers')
                : __('reports.filters.all_centers');
        }

        $names = collect($this->filters()['center_ids'])
            ->map(fn (int $id) => $this->centerNames[$id] ?? null)
            ->filter()
            ->values();

        return $names->isEmpty() ? __('reports.filters.all_centers') : $names->implode('، ');
    }

    /**
     * The entries page filtered to this report's period and centers, and to
     * the given entry types when any.
     *
     * @param  array<int, int>  $entryTypes
     */
    public function entriesUrl(array $entryTypes = []): string
    {
        $filters = $this->filters();

        $tableFilters = [
            'entry_time' => [
                'from' => $filters['from'] !== null ? $filters['from'].' 00:00:00' : null,
                'to' => $filters['to'] !== null ? $filters['to'].' 23:59:59' : null,
            ],
        ];

        $picked = collect((array) ($this->data['center_ids'] ?? []))->filter()->isNotEmpty();

        if ($picked && ! in_array(Auth::user()->role, [Roles::CenterAdmin(), Roles::Cashier()], true)) {
            $tableFilters['center_id'] = ['values' => array_map(strval(...), $filters['center_ids'])];
        }

        if ($entryTypes !== []) {
            $tableFilters['entry_type'] = ['values' => array_map(strval(...), $entryTypes)];
        }

        return EntryResource::getUrl('index', ['filters' => $tableFilters]);
    }

    /** The 80mm end-of-day summary for this report's period and centers. */
    public function dailySummaryUrl(): string
    {
        $filters = $this->filters();

        return route('finance.daily-summary', array_filter([
            'from' => $filters['from'],
            'to' => $filters['to'],
            'center_ids' => collect((array) ($this->data['center_ids'] ?? []))->filter()->values()->all(),
        ], fn ($value) => $value !== null && $value !== []));
    }

    public function oldCurrencyEnabled(): bool
    {
        return FinanceDisplay::enabled();
    }

    public function formatMoney(int $amount): string
    {
        return FinanceDisplay::format($amount);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('toggleOldCurrency')
                ->label(__('reports.actions.old_currency'))
                ->icon('heroicon-o-arrows-right-left')
                ->color(fn (): string => FinanceDisplay::enabled() ? 'warning' : 'gray')
                ->badge(fn (): ?string => FinanceDisplay::enabled() ? __('reports.old_currency.on') : null)
                ->action(function (): void {
                    FinanceDisplay::toggle();
                }),

            Action::make('dailySummary')
                ->label(__('reports.actions.daily_summary'))
                ->icon('heroicon-o-receipt-percent')
                ->color('gray')
                ->visible(fn (): bool => FinanceAccess::permits(UserPermission::PrintFinancialReport))
                ->url(fn (): string => $this->dailySummaryUrl(), shouldOpenInNewTab: true),

            Action::make('print')
                ->label(__('reports.actions.print'))
                ->icon('heroicon-o-printer')
                ->color('primary')
                ->visible(fn (): bool => FinanceAccess::permits(UserPermission::PrintFinancialReport))
                ->action(fn () => $this->dispatch('financial-report-print')),
        ];
    }
}
