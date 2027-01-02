<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\EntryType;
use App\Enums\ExpenseType;
use App\Enums\InvoiceStatus;
use App\Models\CashShift;
use App\Support\MonthlySubscription;
use App\Support\PosCatalog;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class FinanceReportService
{
    /** Names match the default categories in CategorySeeder. */
    public const SALES_CATEGORIES = ['خدمة يومية', 'خدمة ساعية', 'خدمة ورقية'];

    public const UNCLASSIFIED_INCOME = 'unclassified_income';

    /** Admission fees recorded on the entries themselves, not on invoices. */
    public const ADMISSION_DAILY = 'admission_daily';

    public const ADMISSION_DAILY_REDUCED = 'admission_daily_reduced';

    public const ADMISSION_MONTHLY = 'admission_monthly';

    public const ADMISSION_CATEGORIES = [self::ADMISSION_DAILY, self::ADMISSION_DAILY_REDUCED, self::ADMISSION_MONTHLY];

    /** Bucket for invoice lines whose item/service carries no category. */
    protected const UNCATEGORIZED = 'أخرى';

    /**
     * Today's headline numbers for the dashboard.
     *
     * @param  int[]  $centerIds  empty = all centers
     * @return array{sales: int, expenses: int, net: int, invoice_count: int, low_stock_count: int}
     */
    public function todayStats(array $centerIds): array
    {
        $today = now()->toDateString();

        $invoices = DB::table('invoices')
            ->where('status', InvoiceStatus::Paid->value)
            ->whereDate('created_at', $today)
            ->when($centerIds !== [], fn (Builder $query) => $query->whereIn('center_id', $centerIds))
            ->selectRaw('COALESCE(SUM(total), 0) as sales, COUNT(*) as invoice_count')
            ->first();

        $expenses = (int) DB::table('expenses')
            ->whereDate('date', $today)
            ->when($centerIds !== [], fn (Builder $query) => $query->whereIn('center_id', $centerIds))
            ->sum('amount');

        $prefix = DB::getTablePrefix();

        // One grouped pass over the movement log; items with no movements count
        // as zero stock, so a fresh item below its threshold shows up too.
        $lowStock = DB::table('inventory_items')
            ->leftJoin('stock_movements', 'stock_movements.inventory_item_id', '=', 'inventory_items.id')
            ->where('inventory_items.is_active', true)
            ->when($centerIds !== [], fn (Builder $query) => $query->whereIn('inventory_items.center_id', $centerIds))
            ->groupBy('inventory_items.id', 'inventory_items.min_stock_threshold')
            ->havingRaw("COALESCE(SUM({$prefix}stock_movements.quantity), 0) <= {$prefix}inventory_items.min_stock_threshold")
            ->select('inventory_items.id');

        $lowStockCount = DB::query()->fromSub($lowStock, 'low_stock')->count();

        $sales = (int) ($invoices->sales ?? 0);

        return [
            'sales' => $sales,
            'expenses' => $expenses,
            'net' => $sales - $expenses,
            'invoice_count' => (int) ($invoices->invoice_count ?? 0),
            'low_stock_count' => $lowStockCount,
        ];
    }

    /**
     * Paid-invoice revenue per day (and per center when $perCenter) in [$from, $to].
     *
     * @param  int[]  $centerIds  empty = all centers
     * @return Collection<int, object{date: string, center_id: int|null, total: int}>
     */
    public function dailyRevenue(string $from, string $to, array $centerIds, bool $perCenter = false): Collection
    {
        $query = DB::table('invoices')
            ->where('status', InvoiceStatus::Paid->value)
            ->whereRaw('DATE(created_at) BETWEEN ? AND ?', [$from, $to])
            ->when($centerIds !== [], fn (Builder $q) => $q->whereIn('center_id', $centerIds))
            ->selectRaw('DATE(created_at) as date, SUM(total) as total')
            ->groupByRaw('DATE(created_at)');

        if ($perCenter) {
            $query->addSelect('center_id')->groupBy('center_id');
        }

        return $query
            ->orderBy('date')
            ->get()
            ->map(fn (object $row): object => (object) [
                'date' => (string) $row->date,
                'center_id' => $perCenter ? (int) $row->center_id : null,
                'total' => (int) $row->total,
            ]);
    }

    /**
     * Gross sales per category (sum of line totals of PAID invoices in [$from, $to]).
     * Inventory lines bucket by inventory_items.category, service lines by their
     * service category name; lines with neither land in 'أخرى'.
     *
     * @param  int[]  $centerIds  empty = all centers
     * @return Collection<int, object{category: string, total: int}>
     */
    public function salesByCategory(string $from, string $to, array $centerIds): Collection
    {
        $prefix = DB::getTablePrefix();

        // The fallback is inlined (it is a class constant, not user input):
        // with a `?` placeholder ONLY_FULL_GROUP_BY would not recognize the
        // GROUP BY expression as the one in the SELECT list, and a bare
        // `category` alias resolves to the inventory_items column instead.
        $fallback = DB::connection()->getPdo()->quote(self::UNCATEGORIZED);
        $bucket = "COALESCE({$prefix}inventory_items.category, {$prefix}service_categories.name, {$fallback})";

        return DB::table('invoice_items')
            ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->leftJoin('inventory_items', 'inventory_items.id', '=', 'invoice_items.inventory_item_id')
            ->leftJoin('services', 'services.id', '=', 'invoice_items.service_id')
            ->leftJoin('service_categories', 'service_categories.id', '=', 'services.category_id')
            ->where('invoices.status', InvoiceStatus::Paid->value)
            ->whereRaw("DATE({$prefix}invoices.created_at) BETWEEN ? AND ?", [$from, $to])
            ->when($centerIds !== [], fn (Builder $q) => $q->whereIn('invoices.center_id', $centerIds))
            ->selectRaw("{$bucket} as category, SUM({$prefix}invoice_items.line_total) as total")
            ->groupByRaw($bucket)
            ->orderByDesc('total')
            ->get()
            ->map(fn (object $row): object => (object) [
                'category' => (string) $row->category,
                'total' => (int) $row->total,
            ]);
    }

    /**
     * Totals for the unified income + expenses report.
     *
     * @param  array{from?: ?string, to?: ?string, center_ids?: int[], movement?: string, category?: ?string}  $filters
     * @return array{income: int, expenses: int, net: int}
     */
    public function unifiedTotals(array $filters): array
    {
        $filters = $this->normalizeFilters($filters);

        $income = 0;

        if ($this->includesIncome($filters)) {
            $query = $this->incomeQuery($filters);

            // A sales-category filter reports the gross line totals of that
            // category; otherwise income is the invoice total net of discount.
            if ($this->includesInvoiceIncome($filters)) {
                $income = $this->isSalesCategory($filters['category'])
                    ? (int) $query->sum('invoice_items.line_total')
                    : (int) $query->sum('invoices.total');
            }

            foreach ($this->admissionKinds($filters) as $kind => $column) {
                $income += (int) $this->admissionQuery($filters, $kind)->sum($column);
            }

            if ($this->includesSubscriptions($filters)) {
                $income += (int) $this->subscriptionQuery($filters)->sum('amount');
            }
        }

        $expenses = 0;

        if ($this->includesExpenses($filters)) {
            $expenses = (int) $this->expenseQuery($filters)->sum('amount');
        }

        return [
            'income' => $income,
            'expenses' => $expenses,
            'net' => $income - $expenses,
        ];
    }

    /**
     * Paginated unified rows, newest first: one row per invoice / per expense,
     * aggregated in SQL via UNION ALL. Same filter semantics as unifiedTotals,
     * so totals and rows always agree.
     *
     * @param  array{from?: ?string, to?: ?string, center_ids?: int[], movement?: string, category?: ?string}  $filters
     */
    public function unifiedRows(array $filters, int $perPage = 50): LengthAwarePaginator
    {
        $filters = $this->normalizeFilters($filters);
        $prefix = DB::getTablePrefix();

        $parts = [];

        if ($this->includesInvoiceIncome($filters)) {
            $query = $this->incomeQuery($filters);

            if ($this->isSalesCategory($filters['category'])) {
                $query
                    ->selectRaw(
                        "DATE({$prefix}invoices.created_at) as date,"
                        ." 'income' as kind,"
                        ." CAST({$prefix}invoices.number AS CHAR) as reference,"
                        ." {$prefix}invoices.beneficiary_name as description,"
                        .' ? as category,'
                        ." {$prefix}invoices.center_id as center_id,"
                        ." SUM({$prefix}invoice_items.line_total) as amount",
                        [$filters['category']],
                    )
                    // Selected invoice columns are functionally dependent on the key.
                    ->groupBy('invoices.id');
            } else {
                $query->selectRaw(
                    "DATE({$prefix}invoices.created_at) as date,"
                    ." 'income' as kind,"
                    ." CAST({$prefix}invoices.number AS CHAR) as reference,"
                    ." {$prefix}invoices.beneficiary_name as description,"
                    .' NULL as category,'
                    ." {$prefix}invoices.center_id as center_id,"
                    ." {$prefix}invoices.total as amount",
                );
            }

            $parts[] = $query;
        }

        foreach ($this->admissionKinds($filters) as $kind => $column) {
            // One row per center per day, so thousands of visits stay readable.
            $parts[] = $this->admissionQuery($filters, $kind)
                ->selectRaw(
                    "DATE({$prefix}student_entries.entry_time) as date,"
                    ." 'income' as kind,"
                    ." '—' as reference,"
                    .' CONCAT(?, COUNT(*)) as description,'
                    .' ? as category,'
                    ." {$prefix}student_entries.center_id as center_id,"
                    ." SUM({$prefix}student_entries.{$column}) as amount",
                    [__('reports.admission.'.$kind.'_description'), __('reports.admission.'.$kind)],
                )
                ->groupByRaw("DATE({$prefix}student_entries.entry_time), {$prefix}student_entries.center_id");
        }

        if ($this->includesSubscriptions($filters)) {
            // Subscriptions registered for students, one row per center per start day.
            $parts[] = $this->subscriptionQuery($filters)
                ->selectRaw(
                    "{$prefix}student_subscriptions.starts_on as date,"
                    ." 'income' as kind,"
                    ." '—' as reference,"
                    .' CONCAT(?, COUNT(*)) as description,'
                    .' ? as category,'
                    ." {$prefix}student_subscriptions.center_id as center_id,"
                    ." SUM({$prefix}student_subscriptions.amount) as amount",
                    [__('reports.admission.registered_subscriptions_description'), __('reports.admission.'.self::ADMISSION_MONTHLY)],
                )
                ->groupBy('student_subscriptions.starts_on', 'student_subscriptions.center_id');
        }

        if ($this->includesExpenses($filters)) {
            $parts[] = $this->expenseQuery($filters)->selectRaw(
                "{$prefix}expenses.date as date,"
                ." 'expense' as kind,"
                ." CAST({$prefix}expenses.id AS CHAR) as reference,"
                ." {$prefix}expenses.payee as description,"
                ." {$prefix}expenses.type as category,"
                ." {$prefix}expenses.center_id as center_id,"
                ." {$prefix}expenses.amount as amount",
            );
        }

        if ($parts === []) {
            // Contradictory filters (e.g. movement=income with an expense-type
            // category) legitimately select nothing.
            $parts[] = DB::table('expenses')
                ->whereRaw('1 = 0')
                ->selectRaw(
                    "{$prefix}expenses.date as date, '' as kind, '' as reference,"
                    ." '' as description, NULL as category, 0 as center_id, 0 as amount",
                );
        }

        $union = array_shift($parts);

        foreach ($parts as $part) {
            $union = $union->unionAll($part);
        }

        return DB::query()
            ->fromSub($union, 'movements')
            ->orderByDesc('date')
            ->orderBy('kind')
            ->orderByDesc('reference')
            ->paginate($perPage)
            ->through(fn (object $row): object => (object) [
                'date' => (string) $row->date,
                'kind' => (string) $row->kind,
                'reference' => (string) $row->reference,
                'description' => (string) $row->description,
                'category' => $row->category === null ? null : (string) $row->category,
                'center_id' => (int) $row->center_id,
                'amount' => (int) $row->amount,
            ]);
    }

    /**
     * What was sold in [from, to], laid out like the old Java "أرشيف المواد"
     * report: one row per item / service / admission type with its quantity
     * and total, grouped into the point-of-sale tabs. It never names a
     * student or a customer.
     *
     * Rows are gross line totals; invoice discounts are reported apart, so
     * gross - discounts equals the income in unifiedTotals().
     *
     * With a shift it lists exactly the invoices and visits that shift counts,
     * instead of a date range, so the two can be read side by side.
     *
     * @param  array{from?: ?string, to?: ?string, center_ids?: int[], shift?: CashShift}  $filters
     * @return array{
     *     groups: list<array{name: string, rows: list<object{name: string, unit: string, price: ?int, quantity: int, total: int}>, quantity: int, total: int}>,
     *     entries: array{count: int, total: int, free: int},
     *     food: int, drinks: int, other: int, gross: int, discounts: int, net: int
     * }
     */
    public function materialsArchive(array $filters): array
    {
        $filters = $this->normalizeFilters($filters);

        /** @var array<string, array<string, object>> $groups group => row key => row */
        $groups = [];

        foreach ($this->soldLines($filters) as $line) {
            $key = $line->name."\0".$line->unit."\0".$line->price;
            $existing = $groups[$line->group][$key] ?? null;

            if ($existing !== null) {
                $existing->quantity += $line->quantity;
                $existing->total += $line->total;

                continue;
            }

            $groups[$line->group][$key] = (object) [
                'name' => $line->name,
                'unit' => $line->unit,
                'price' => $line->price,
                'quantity' => $line->quantity,
                'total' => $line->total,
            ];
        }

        // Imported invoices may carry a total without (all of) their lines;
        // that remainder gets its own row so the archive still adds up to
        // the invoice income.
        $lineGross = 0;

        foreach ($groups as $rows) {
            $lineGross += array_sum(array_column($rows, 'total'));
        }

        $discounts = (int) $this->paidInvoices($filters)->sum('invoices.discount');
        $unitemized = (int) $this->paidInvoices($filters)->sum('invoices.total') + $discounts - $lineGross;

        if ($unitemized !== 0) {
            $groups[self::UNCATEGORIZED]["\0unitemized"] = (object) [
                'name' => __('reports.archive.unitemized'),
                'unit' => __('reports.archive.invoice'),
                'price' => null,
                'quantity' => $this->paidInvoices($filters)
                    ->whereNotExists(fn (Builder $q) => $q->from('invoice_items')->whereColumn('invoice_items.invoice_id', 'invoices.id'))
                    ->count(),
                'total' => $unitemized,
            ];
        }

        $entries = $this->entryRows($filters);

        $entryTotals = ['count' => 0, 'total' => 0, 'free' => 0];

        foreach ($entries as $type => $row) {
            $entryTotals['count'] += $row->quantity;
            $entryTotals['total'] += $row->total;

            if ($type === EntryType::Free()) {
                $entryTotals['free'] += $row->quantity;
            }
        }

        // Admissions always lead, as on the Java report and the POS tabs.
        $ordered = [];

        if ($entries !== []) {
            $ordered[PosCatalog::ADMISSIONS] = array_values($entries);
        }

        $fixed = array_flip(PosCatalog::TABS);

        uksort($groups, function (string $a, string $b) use ($fixed): int {
            $rank = fn (string $group): int => $group === self::UNCATEGORIZED ? PHP_INT_MAX : ($fixed[$group] ?? count($fixed));

            return [$rank($a), $a] <=> [$rank($b), $b];
        });

        foreach ($groups as $name => $rows) {
            $rows = array_values($rows);
            usort($rows, fn (object $a, object $b): int => [$a->name, $a->price] <=> [$b->name, $b->price]);
            $ordered[$name] = array_merge($ordered[$name] ?? [], $rows);
        }

        $result = [];
        $food = 0;
        $drinks = 0;
        $gross = 0;

        foreach ($ordered as $name => $rows) {
            $total = array_sum(array_column($rows, 'total'));

            $result[] = [
                'name' => (string) $name,
                'rows' => $rows,
                'quantity' => array_sum(array_column($rows, 'quantity')),
                'total' => $total,
            ];

            $gross += $total;

            if ($name === PosCatalog::FOOD) {
                $food = $total;
            } elseif ($name === PosCatalog::DRINKS) {
                $drinks = $total;
            }
        }

        return [
            'groups' => $result,
            'entries' => $entryTotals,
            'food' => $food,
            'drinks' => $drinks,
            'other' => $gross - $food - $drinks,
            'gross' => $gross,
            'discounts' => $discounts,
            'net' => $gross - $discounts,
        ];
    }

    /**
     * Paid invoice lines in the range, summed per item or service and price.
     *
     * @param  array{from: ?string, to: ?string, center_ids: int[]}  $filters
     * @return list<object{group: string, name: string, unit: string, price: int, quantity: int, total: int}>
     */
    protected function soldLines(array $filters): array
    {
        $prefix = DB::getTablePrefix();

        $columns = [
            'invoice_items.inventory_item_id',
            'invoice_items.service_id',
            'invoice_items.unit_price',
            'inventory_items.name',
            'inventory_items.category',
            'inventory_items.unit',
            'services.name',
            'services.reference_column_name',
            'service_categories.name',
            'service_categories.unit',
        ];

        $rows = $this->paidInvoices($filters)
            ->join('invoice_items', 'invoice_items.invoice_id', '=', 'invoices.id')
            ->leftJoin('inventory_items', 'inventory_items.id', '=', 'invoice_items.inventory_item_id')
            ->leftJoin('services', 'services.id', '=', 'invoice_items.service_id')
            ->leftJoin('service_categories', 'service_categories.id', '=', 'services.category_id')
            ->selectRaw(
                "{$prefix}invoice_items.inventory_item_id as item_id,"
                ." {$prefix}invoice_items.service_id as service_id,"
                ." {$prefix}invoice_items.unit_price as price,"
                ." {$prefix}inventory_items.name as item_name,"
                ." {$prefix}inventory_items.category as item_category,"
                ." {$prefix}inventory_items.unit as item_unit,"
                ." {$prefix}services.name as service_name,"
                ." {$prefix}services.reference_column_name as service_reference,"
                ." {$prefix}service_categories.name as service_category,"
                ." {$prefix}service_categories.unit as service_unit,"
                ." SUM({$prefix}invoice_items.quantity) as quantity,"
                ." SUM({$prefix}invoice_items.line_total) as total",
            )
            ->groupBy($columns)
            ->get();

        return $rows->map(function (object $row): object {
            $isItem = $row->item_id !== null;

            if ($isItem) {
                $group = PosCatalog::tabForItem($row->item_category) ?? self::UNCATEGORIZED;
                $unitKey = 'inventory.units.'.$row->item_unit;
                $unit = $row->item_unit === null ? '—' : (trans()->has($unitKey) ? __($unitKey) : (string) $row->item_unit);
            } else {
                $group = $row->service_id !== null
                    ? PosCatalog::tabForService($row->service_reference, $row->service_category)
                    : self::UNCATEGORIZED;
                $unit = trim((string) $row->service_unit);
                $unitKey = 'general.services_module.units.'.$unit;
                $unit = $unit === '' ? '—' : (trans()->has($unitKey) ? __($unitKey) : $unit);
            }

            return (object) [
                'group' => $group,
                'name' => (string) ($isItem ? $row->item_name : ($row->service_name ?? self::UNCATEGORIZED)),
                'unit' => $unit,
                'price' => (int) $row->price,
                'quantity' => (int) $row->quantity,
                'total' => (int) $row->total,
            ];
        })->values()->all();
    }

    /**
     * Visits in the range per entry type, with the admission fees they paid
     * (the same fees unifiedTotals counts as income).
     *
     * @param  array{from: ?string, to: ?string, center_ids: int[]}  $filters
     * @return array<int, object{name: string, unit: string, price: ?int, quantity: int, total: int}> entry type => row
     */
    protected function entryRows(array $filters): array
    {
        $prefix = DB::getTablePrefix();
        $daily = Schema::hasColumn('student_entries', 'daily_admission_fee')
            ? "SUM(COALESCE({$prefix}student_entries.daily_admission_fee, 0))"
            : '0';
        $monthly = Schema::hasColumn('student_entries', 'monthly_admission_fee')
            ? "SUM(CASE WHEN {$prefix}student_entries.monthly_status = ? THEN COALESCE({$prefix}student_entries.monthly_admission_fee, 0) ELSE 0 END)"
            : '0';

        $entries = $filters['shift'] !== null
            ? $filters['shift']->countedEntries()->toBase()
            : DB::table('student_entries');

        $rows = $entries
            ->when($filters['from'] !== null, fn (Builder $q) => $q->where('student_entries.entry_time', '>=', $filters['from'].' 00:00:00'))
            ->when($filters['to'] !== null, fn (Builder $q) => $q->where('student_entries.entry_time', '<=', $filters['to'].' 23:59:59'))
            ->when($filters['center_ids'] !== [], fn (Builder $q) => $q->whereIn('student_entries.center_id', $filters['center_ids']))
            ->selectRaw(
                "{$prefix}student_entries.entry_type as entry_type, COUNT(*) as quantity, {$daily} as daily_fees, {$monthly} as monthly_fees",
                $monthly === '0' ? [] : [MonthlySubscription::CHARGED],
            )
            ->groupBy('student_entries.entry_type')
            ->orderBy('student_entries.entry_type')
            ->get();

        $result = [];

        foreach ($rows as $row) {
            $type = (int) $row->entry_type;
            $quantity = (int) $row->quantity;

            // Only daily fees and charged monthly subscriptions are income;
            // every other type (free, course, hall, …) is counted at zero.
            $total = match ($type) {
                EntryType::Daily(), EntryType::DailyReduced() => (int) $row->daily_fees,
                EntryType::Monthly() => (int) $row->monthly_fees,
                default => 0,
            };

            $nameKey = 'general.entry-types.'.$type;

            $result[$type] = (object) [
                'name' => trans()->has($nameKey) ? __($nameKey) : (string) $type,
                'unit' => __('reports.archive.visit'),
                // One price only when every visit paid the same fee.
                'price' => in_array($type, EntryType::dailyValues(), true) && $quantity > 0 && $total % $quantity === 0 ? intdiv($total, $quantity) : ($total === 0 ? 0 : null),
                'quantity' => $quantity,
                'total' => $total,
            ];
        }

        return $result;
    }

    /** @param  array{from: ?string, to: ?string, center_ids: int[]}  $filters */
    protected function paidInvoices(array $filters): Builder
    {
        $prefix = DB::getTablePrefix();

        return DB::table('invoices')
            ->where('invoices.status', InvoiceStatus::Paid->value)
            ->when($filters['shift'] !== null, fn (Builder $q) => $q->whereIn('invoices.id', $filters['shift']->countedInvoices()->select('id')->toBase()))
            ->when($filters['from'] !== null, fn (Builder $q) => $q->whereRaw("DATE({$prefix}invoices.created_at) >= ?", [$filters['from']]))
            ->when($filters['to'] !== null, fn (Builder $q) => $q->whereRaw("DATE({$prefix}invoices.created_at) <= ?", [$filters['to']]))
            ->when($filters['center_ids'] !== [], fn (Builder $q) => $q->whereIn('invoices.center_id', $filters['center_ids']));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{from: ?string, to: ?string, center_ids: int[], movement: string, category: ?string, shift: ?CashShift}
     */
    protected function normalizeFilters(array $filters): array
    {
        return [
            'from' => $filters['from'] ?? null,
            'to' => $filters['to'] ?? null,
            'center_ids' => array_map(intval(...), $filters['center_ids'] ?? []),
            'movement' => $filters['movement'] ?? 'all',
            'category' => $filters['category'] ?? null,
            'shift' => $filters['shift'] ?? null,
        ];
    }

    protected function isSalesCategory(?string $category): bool
    {
        return $category === self::UNCLASSIFIED_INCOME || in_array($category, self::SALES_CATEGORIES, true);
    }

    protected function isExpenseCategory(?string $category): bool
    {
        return $category !== null && in_array($category, ExpenseType::values(), true);
    }

    /** @param  array{movement: string, category: ?string}  $filters */
    protected function includesIncome(array $filters): bool
    {
        return $filters['movement'] !== 'expenses' && ! $this->isExpenseCategory($filters['category']);
    }

    /** @param  array{movement: string, category: ?string}  $filters */
    protected function includesExpenses(array $filters): bool
    {
        return $filters['movement'] !== 'income' && ! $this->isSalesCategory($filters['category'])
            && ! $this->isAdmissionCategory($filters['category']);
    }

    protected function isAdmissionCategory(?string $category): bool
    {
        return in_array($category, self::ADMISSION_CATEGORIES, true);
    }

    /** @param  array{movement: string, category: ?string}  $filters */
    protected function includesInvoiceIncome(array $filters): bool
    {
        return $this->includesIncome($filters) && ! $this->isAdmissionCategory($filters['category']);
    }

    /**
     * Admission fee kinds in the report => their fee column; none while a
     * sales category is filtered, or before the columns exist.
     *
     * @param  array{movement: string, category: ?string}  $filters
     * @return array<string, string>
     */
    protected function admissionKinds(array $filters): array
    {
        if (! $this->includesIncome($filters) || $this->isSalesCategory($filters['category'])) {
            return [];
        }

        $kinds = [];

        if (Schema::hasColumn('student_entries', 'daily_admission_fee')) {
            $kinds[self::ADMISSION_DAILY] = 'daily_admission_fee';
            $kinds[self::ADMISSION_DAILY_REDUCED] = 'daily_admission_fee';
        }

        if (Schema::hasColumn('student_entries', 'monthly_admission_fee')) {
            $kinds[self::ADMISSION_MONTHLY] = 'monthly_admission_fee';
        }

        return $filters['category'] === null
            ? $kinds
            : array_intersect_key($kinds, [$filters['category'] => true]);
    }

    /**
     * Entries whose admission fee of $kind counts as income under the filters:
     * daily visits with a recorded fee, and monthly visits that paid the
     * subscription (covered visits carry no fee).
     *
     * @param  array{from: ?string, to: ?string, center_ids: int[], movement: string, category: ?string}  $filters
     */
    protected function admissionQuery(array $filters, string $kind): Builder
    {
        $type = match ($kind) {
            self::ADMISSION_DAILY => EntryType::Daily,
            self::ADMISSION_DAILY_REDUCED => EntryType::DailyReduced,
            default => EntryType::Monthly,
        };
        $daily = $type->isDaily();

        return DB::table('student_entries')
            ->where('student_entries.entry_type', $type->value)
            ->whereNotNull($daily ? 'student_entries.daily_admission_fee' : 'student_entries.monthly_admission_fee')
            ->when(! $daily, fn (Builder $q) => $q->where('student_entries.monthly_status', MonthlySubscription::CHARGED))
            ->when($filters['from'] !== null, fn (Builder $q) => $q->where('student_entries.entry_time', '>=', $filters['from'].' 00:00:00'))
            ->when($filters['to'] !== null, fn (Builder $q) => $q->where('student_entries.entry_time', '<=', $filters['to'].' 23:59:59'))
            ->when($filters['center_ids'] !== [], fn (Builder $q) => $q->whereIn('student_entries.center_id', $filters['center_ids']));
    }

    /**
     * Whether the subscriptions registered for students count under the
     * filters: wherever the monthly admission fees do.
     *
     * @param  array{movement: string, category: ?string}  $filters
     */
    protected function includesSubscriptions(array $filters): bool
    {
        return array_key_exists(self::ADMISSION_MONTHLY, $this->admissionKinds($filters))
            && Schema::hasTable('student_subscriptions');
    }

    /**
     * Registered subscriptions under the filters: income of the center they
     * were paid in, on the day they start.
     *
     * @param  array{from: ?string, to: ?string, center_ids: int[], movement: string, category: ?string}  $filters
     */
    protected function subscriptionQuery(array $filters): Builder
    {
        return DB::table('student_subscriptions')
            ->when($filters['from'] !== null, fn (Builder $q) => $q->where('student_subscriptions.starts_on', '>=', $filters['from']))
            ->when($filters['to'] !== null, fn (Builder $q) => $q->where('student_subscriptions.starts_on', '<=', $filters['to']))
            ->when($filters['center_ids'] !== [], fn (Builder $q) => $q->whereIn('student_subscriptions.center_id', $filters['center_ids']));
    }

    /**
     * Paid invoices under the unified filters; with a sales-category filter the
     * invoice_items/category joins are attached and lines restricted to it.
     *
     * @param  array{from: ?string, to: ?string, center_ids: int[], movement: string, category: ?string}  $filters
     */
    protected function incomeQuery(array $filters): Builder
    {
        $prefix = DB::getTablePrefix();

        $query = DB::table('invoices')
            ->where('invoices.status', InvoiceStatus::Paid->value)
            ->when($filters['from'] !== null, fn (Builder $q) => $q->whereRaw("DATE({$prefix}invoices.created_at) >= ?", [$filters['from']]))
            ->when($filters['to'] !== null, fn (Builder $q) => $q->whereRaw("DATE({$prefix}invoices.created_at) <= ?", [$filters['to']]))
            ->when($filters['center_ids'] !== [], fn (Builder $q) => $q->whereIn('invoices.center_id', $filters['center_ids']));

        if ($this->isSalesCategory($filters['category'])) {
            $query
                ->join('invoice_items', 'invoice_items.invoice_id', '=', 'invoices.id')
                ->leftJoin('inventory_items', 'inventory_items.id', '=', 'invoice_items.inventory_item_id')
                ->leftJoin('services', 'services.id', '=', 'invoice_items.service_id')
                ->leftJoin('service_categories', 'service_categories.id', '=', 'services.category_id')
                ->whereRaw(
                    "COALESCE(NULLIF(TRIM({$prefix}inventory_items.category), ''), NULLIF(TRIM({$prefix}service_categories.name), ''), ?) = ?",
                    [self::UNCLASSIFIED_INCOME, $filters['category']],
                );
        }

        return $query;
    }

    /**
     * Expenses under the unified filters.
     *
     * @param  array{from: ?string, to: ?string, center_ids: int[], movement: string, category: ?string}  $filters
     */
    protected function expenseQuery(array $filters): Builder
    {
        return DB::table('expenses')
            ->when($filters['from'] !== null, fn (Builder $q) => $q->where('expenses.date', '>=', $filters['from']))
            ->when($filters['to'] !== null, fn (Builder $q) => $q->where('expenses.date', '<=', $filters['to']))
            ->when($filters['center_ids'] !== [], fn (Builder $q) => $q->whereIn('expenses.center_id', $filters['center_ids']))
            ->when($this->isExpenseCategory($filters['category']), fn (Builder $q) => $q->where('expenses.type', $filters['category']));
    }
}
