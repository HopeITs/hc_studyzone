<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\EntryType;
use App\Enums\InvoiceStatus;
use App\Support\JavaSaleLine;
use App\Support\MonthlySubscription;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * What an old-system sales file would add to a center, shown before anything
 * is saved: the sections that go in, the ones left out, and the ones left to
 * the dashboard. Reads only.
 *
 * Where the dashboard already holds a sale, it is the dashboard's and the
 * import leaves it out, so the finance report counts it once; older days
 * have only the Java record. A service (printing, internet, paper, ...) goes
 * by its day. A monthly subscription goes by the day the center began registering
 * subscriptions on the dashboard: the two systems may date the same
 * subscription differently.
 */
class JavaSalesPreview
{
    private const NAMES_SHOWN = 6;

    public const SUBSCRIPTION = 'subscription';

    /** services.reference_column_name of paper, cardboard and other sheets (spelled so in the data). */
    private const STATIONERY = 'stationary';

    /** Counted together: the old POS did not tell a plotter from a printer. */
    private const SAME_KIND = ['use_plotter' => 'use_printer'];

    /**
     * @param  array<array-key, array{date: CarbonInterface, lines: list<array{section: ?string, name: string, quantity: int, unit_price: int, line_total: int}>}>  $invoices
     * @param  list<string>  $excludedSections
     * @return array{imported: list<array<string, mixed>>, excluded: list<array<string, mixed>>, on_dashboard: list<array<string, mixed>>, imported_total: int, excluded_total: int, on_dashboard_total: int, missing_entry_days: int, missing_entry_total: int, item_overlap_days: int, item_overlap_total: int}
     */
    public function build(array $invoices, int $centerId, array $excludedSections): array
    {
        $sections = ['imported' => [], 'excluded' => [], 'on_dashboard' => []];
        $javaEntries = [];
        $javaItemDays = [];
        $days = array_map(fn (array $invoice): string => $invoice['date']->toDateString(), array_values($invoices));
        $dashboard = $days === [] ? [] : $this->dashboardSales($centerId, min($days), max($days));

        foreach ($invoices as $invoice) {
            $day = $invoice['date']->toDateString();

            foreach ($invoice['lines'] as $line) {
                ['section' => $section, 'name' => $name, 'line_total' => $total] = $line;
                $excluded = JavaSaleLine::isExcluded($section, $name, $excludedSections);
                $side = match (true) {
                    $excluded => 'excluded',
                    self::isOnDashboard($dashboard, self::kind($name), $day) => 'on_dashboard',
                    default => 'imported',
                };

                $group = $sections[$side][$section ?? ''] ?? ['quantity' => 0, 'total' => 0, 'names' => []];
                $group['quantity'] += $line['quantity'];
                $group['total'] += $total;
                $group['names'][$name] = ($group['names'][$name] ?? 0) + $total;
                $sections[$side][$section ?? ''] = $group;

                if ($excluded) {
                    $javaEntries[$day] = ($javaEntries[$day] ?? 0) + $total;
                } elseif ($side === 'imported' && self::kind($name) === null) {
                    $javaItemDays[$day] = true;
                }
            }
        }

        $missing = $days === [] ? [] : array_diff_key(
            array_filter($javaEntries),
            $this->dashboardEntryDays($centerId, min($days), max($days)),
        );

        // Goods (buffet, stationery) sold on the dashboard on a day Java also
        // sold goods: the same sale may be in both, and only the person
        // importing can tell, by leaving the section out.
        $overlap = $javaItemDays === [] ? [] : array_intersect_key(
            $this->dashboardItemSales($centerId, min($days), max($days)),
            $javaItemDays,
        );

        return [
            'imported' => $this->sectionRows($sections['imported']),
            'excluded' => $this->sectionRows($sections['excluded']),
            'on_dashboard' => $this->sectionRows($sections['on_dashboard']),
            'imported_total' => array_sum(array_column($sections['imported'], 'total')),
            'excluded_total' => array_sum(array_column($sections['excluded'], 'total')),
            'on_dashboard_total' => array_sum(array_column($sections['on_dashboard'], 'total')),
            'missing_entry_days' => count($missing),
            'missing_entry_total' => array_sum($missing),
            'item_overlap_days' => count($overlap),
            'item_overlap_total' => array_sum($overlap),
        ];
    }

    /**
     * @param  array<string, array{quantity: int, total: int, names: array<string, int>}>  $sections
     * @return list<array{section: string, quantity: int, total: int, names: list<string>, more: int}>
     */
    private function sectionRows(array $sections): array
    {
        uasort($sections, fn (array $a, array $b): int => $b['total'] <=> $a['total']);
        $rows = [];

        foreach ($sections as $section => $group) {
            arsort($group['names']);
            $names = array_map(strval(...), array_keys($group['names']));

            $rows[] = [
                'section' => (string) $section,
                'quantity' => $group['quantity'],
                'total' => $group['total'],
                'names' => array_slice($names, 0, self::NAMES_SHOWN),
                'more' => max(0, count($names) - self::NAMES_SHOWN),
            ];
        }

        return $rows;
    }

    /** What the dashboard may already hold of this item: a service reference, SUBSCRIPTION, or null. */
    public static function kind(string $name): ?string
    {
        return JavaSaleLine::serviceReference($name)
            ?? (JavaSaleLine::isSubscription($name) ? self::SUBSCRIPTION : null);
    }

    /**
     * Whether this sale is already on the dashboard (see the class comment).
     *
     * @param  array<string, array<string, int>>  $dashboard  from dashboardSales()
     */
    public static function isOnDashboard(array $dashboard, ?string $kind, string $day): bool
    {
        $days = array_filter($dashboard[$kind ?? ''] ?? []);

        if ($kind === self::SUBSCRIPTION) {
            return $days !== [] && $day >= min(array_keys($days));
        }

        return isset($days[$day]);
    }

    /** @return array<string, array<string, int>> kind => day => amount, as the finance report counts it */
    public function dashboardSales(int $centerId, string $from, string $to): array
    {
        $prefix = DB::getTablePrefix();
        $range = [$from.' 00:00:00', $to.' 23:59:59'];
        $sales = [];

        $services = DB::table('invoice_items')
            ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->join('services', 'services.id', '=', 'invoice_items.service_id')
            ->where('invoices.center_id', $centerId)
            ->where('invoices.status', InvoiceStatus::Paid->value)
            ->whereBetween('invoices.created_at', $range)
            ->groupByRaw("{$prefix}services.reference_column_name, {$prefix}services.name, DATE({$prefix}invoices.created_at)")
            ->selectRaw("{$prefix}services.reference_column_name as reference, {$prefix}services.name as name, DATE({$prefix}invoices.created_at) as sale_day, SUM({$prefix}invoice_items.line_total) as total")
            ->get();

        foreach ($services as $row) {
            foreach (self::dashboardKinds($row->reference, (string) $row->name) as $kind) {
                $sales[$kind][$row->sale_day] = ($sales[$kind][$row->sale_day] ?? 0) + (int) $row->total;
            }
        }

        // From the start, not from $from: the first subscription ever is what
        // decides, even when the file begins after it.
        $paidOnEntry = DB::table('student_entries')
            ->where('center_id', $centerId)
            ->where('entry_type', EntryType::Monthly->value)
            ->where('monthly_status', MonthlySubscription::CHARGED)
            ->where('entry_time', '<=', $range[1])
            ->groupByRaw('DATE(entry_time)')
            ->selectRaw('DATE(entry_time) as sale_day, SUM(monthly_admission_fee) as total')
            ->get();

        $registered = DB::table('student_subscriptions')
            ->where('center_id', $centerId)
            ->where('starts_on', '<=', $to)
            ->groupByRaw('DATE(starts_on)')
            ->selectRaw('DATE(starts_on) as sale_day, SUM(amount) as total')
            ->get();

        foreach ($paidOnEntry->concat($registered) as $row) {
            $sales[self::SUBSCRIPTION][$row->sale_day] = ($sales[self::SUBSCRIPTION][$row->sale_day] ?? 0) + (int) $row->total;
        }

        return $sales;
    }

    /**
     * Every kind() a dashboard service answers for. Paper and cardboard share
     * one reference there, so they are told apart by name and size; an old
     * item without a size matches any size.
     *
     * @return list<string>
     */
    private static function dashboardKinds(?string $reference, string $name): array
    {
        $isStationery = $reference === null || $reference === self::STATIONERY;
        $kind = $isStationery ? JavaSaleLine::serviceReference($name) : (self::SAME_KIND[$reference] ?? $reference);

        return $kind === null ? [] : array_values(array_unique([
            $kind,
            preg_replace('/^(paper|cardboard)_a\d$/', '$1', $kind),
        ]));
    }

    /** @return array<string, int> day => what the dashboard itself sold of stock items that day (Java imports left out) */
    private function dashboardItemSales(int $centerId, string $from, string $to): array
    {
        $prefix = DB::getTablePrefix();

        return DB::table('invoice_items')
            ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->where('invoices.center_id', $centerId)
            ->where('invoices.status', InvoiceStatus::Paid->value)
            ->whereBetween('invoices.created_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->whereNotNull('invoice_items.inventory_item_id')
            ->where(fn ($query) => $query->whereNull('invoices.legacy_key')
                ->orWhere('invoices.legacy_key', 'not like', JavaSalesImporter::INVOICE_KEY_PREFIX.'%'))
            ->groupByRaw("DATE({$prefix}invoices.created_at)")
            ->selectRaw("DATE({$prefix}invoices.created_at) as sale_day, SUM({$prefix}invoice_items.line_total) as total")
            ->pluck('total', 'sale_day')
            ->map(fn ($total): int => (int) $total)
            ->filter()
            ->all();
    }

    /** @return array<string, mixed> the days with daily entry fees on the dashboard, as keys */
    private function dashboardEntryDays(int $centerId, string $from, string $to): array
    {
        return DB::table('student_entries')
            ->where('center_id', $centerId)
            ->whereIn('entry_type', EntryType::dailyValues())
            ->whereBetween('entry_time', [$from.' 00:00:00', $to.' 23:59:59'])
            ->where('daily_admission_fee', '>', 0)
            ->groupByRaw('DATE(entry_time)')
            ->selectRaw('DATE(entry_time) as sale_day, COUNT(*) as entries')
            ->pluck('entries', 'sale_day')
            ->all();
    }
}
