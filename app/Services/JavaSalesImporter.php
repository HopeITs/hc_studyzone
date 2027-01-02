<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\InventoryCategory;
use App\Enums\InvoiceStatus;
use App\Models\InventoryItem;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Support\JavaSaleLine;
use App\Support\JavaSalesSheet;
use App\Support\XlsxStreamReader;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * Imports old Java POS sales into one center's invoices, from either:
 * - the raw Excel export of the Java database (one sheet per table, as
 *   converted at the centers): converted here with JavaSalesExporter, which
 *   leaves out the entry-fee sections and applies the currency switch date;
 * - or the converted sales sheet (JavaSalesSheet, from
 *   finance:java-sales-export), already in the new currency.
 *
 * - Rows sharing an old invoice number become one Paid invoice dated on the
 *   old invoice's date, with no shift and no stock movements: history, like
 *   the other legacy imports (the stock count is taken separately).
 * - Items are matched by name within the center; a missing item is created
 *   as an inactive placeholder (legacy_key "java-item:…") that the stock
 *   Excel import later adopts instead of refusing it as a duplicate.
 * - Re-uploading is safe: each invoice keeps legacy_key "java:<number>".
 *   An unchanged invoice is skipped; one whose lines changed (a day that was
 *   still open in an earlier backup) is replaced.
 * - Amounts are in the NEW currency. Historical months are usually locked,
 *   so the locked-month guards are bypassed (general admin only, in the UI).
 * - Any error: nothing is saved.
 */
class JavaSalesImporter
{
    public const INVOICE_KEY_PREFIX = 'java:';

    public const ITEM_KEY_PREFIX = 'java-item:';

    /** Median unit price above this almost surely means old-currency amounts. */
    private const OLD_CURRENCY_MEDIAN = 1000;

    private const INSERT_CHUNK = 500;

    /** @var list<string> */
    public array $errors = [];

    /**
     * @return array{type: string, invoices_created: int, invoices_replaced: int, invoices_skipped: int, lines: int, total: int, items_created: int, first: ?string, last: ?string}
     */
    public function import(
        string $path,
        int $centerId,
        ?int $userId,
        bool $dryRun = false,
        array $excludedSections = JavaSalesExporter::ENTRY_SECTIONS,
        ?CarbonInterface $newCurrencyFrom = null,
    ): array {
        $this->errors = [];
        $stats = [
            'type' => 'java_sales', 'invoices_created' => 0, 'invoices_replaced' => 0, 'invoices_skipped' => 0,
            'lines' => 0, 'total' => 0, 'items_created' => 0, 'first' => null, 'last' => null,
            'excluded_lines' => 0, 'excluded_total' => 0, 'dashboard_lines' => 0, 'dashboard_total' => 0,
        ];

        $workbook = new XlsxStreamReader($path);

        if (JavaSalesExporter::isRawWorkbook($workbook)) {
            $rows = $this->rawRows($workbook, $excludedSections, $newCurrencyFrom, $stats);

            if ($this->errors !== []) {
                return $stats;
            }
        } else {
            $rows = $this->sheetRows($workbook);
        }

        if ($rows === null) {
            return ['type' => 'other'] + $stats;
        }

        // The raw export was already filtered while reading; the converted
        // sheet is filtered here.
        $invoices = $this->withoutExcluded($this->parse($rows), $excludedSections, $stats);
        $invoices = $this->withoutDashboardServices($invoices, $centerId, $stats);

        if ($invoices === [] && $this->errors === []) {
            $this->errors[] = 'الملف لا يحتوي أي سطر مبيعات.';
        }

        $this->assertNewCurrency($invoices);

        if ($this->errors !== []) {
            return $stats;
        }

        DB::beginTransaction();

        try {
            $stats = Invoice::withoutLockedMonthGuard(
                fn () => InvoiceItem::withoutLockedMonthGuard(
                    fn () => $this->save($invoices, $centerId, $userId, $stats)
                )
            );
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        $dryRun ? DB::rollBack() : DB::commit();

        return $stats;
    }

    /**
     * What import() would save from this file, without saving anything; null
     * when it is not a sales file. Problems are left in $errors.
     *
     * @param  list<string>  $excludedSections
     * @return array<string, mixed>|null see JavaSalesPreview::build()
     */
    public function preview(
        string $path,
        int $centerId,
        array $excludedSections = JavaSalesExporter::ENTRY_SECTIONS,
        ?CarbonInterface $newCurrencyFrom = null,
    ): ?array {
        $this->errors = [];
        $stats = [];
        $workbook = new XlsxStreamReader($path);

        // Nothing is excluded while reading, so what is left out can be shown.
        $rows = JavaSalesExporter::isRawWorkbook($workbook)
            ? $this->rawRows($workbook, [], $newCurrencyFrom, $stats)
            : $this->sheetRows($workbook);

        if ($rows === null) {
            return null;
        }

        $invoices = $this->errors === [] ? $this->parse($rows) : [];
        $this->assertNewCurrency($invoices);

        return app(JavaSalesPreview::class)->build($this->errors === [] ? $invoices : [], $centerId, $excludedSections);
    }

    /**
     * @param  array<array-key, array{date: Carbon, lines: list<array<string, mixed>>}>  $invoices
     * @param  list<string>  $excludedSections
     * @param  array<string, mixed>  $stats
     * @return array<array-key, array{date: Carbon, lines: list<array<string, mixed>>}>
     */
    private function withoutExcluded(array $invoices, array $excludedSections, array &$stats): array
    {
        foreach ($invoices as $number => $invoice) {
            $kept = [];

            foreach ($invoice['lines'] as $line) {
                if (JavaSaleLine::isExcluded($line['section'], $line['name'], $excludedSections)) {
                    $stats['excluded_lines']++;
                    $stats['excluded_total'] += $line['line_total'];

                    continue;
                }

                $kept[] = $line;
            }

            $invoices[$number]['lines'] = $kept;
        }

        return array_filter($invoices, fn (array $invoice): bool => $invoice['lines'] !== []);
    }

    /**
     * Leaves to the dashboard what it already holds (services of the same day,
     * subscriptions since it began registering them: see JavaSalesPreview), so
     * the finance report counts each sale once.
     *
     * @param  array<array-key, array{date: Carbon, lines: list<array<string, mixed>>}>  $invoices
     * @param  array<string, mixed>  $stats
     * @return array<array-key, array{date: Carbon, lines: list<array<string, mixed>>}>
     */
    private function withoutDashboardServices(array $invoices, int $centerId, array &$stats): array
    {
        if ($invoices === []) {
            return $invoices;
        }

        $days = array_map(fn (array $invoice): string => $invoice['date']->toDateString(), array_values($invoices));
        $dashboard = app(JavaSalesPreview::class)->dashboardSales($centerId, min($days), max($days));

        foreach ($invoices as $number => $invoice) {
            $day = $invoice['date']->toDateString();
            $kept = [];

            foreach ($invoice['lines'] as $line) {
                if (JavaSalesPreview::isOnDashboard($dashboard, JavaSalesPreview::kind($line['name']), $day)) {
                    $stats['dashboard_lines']++;
                    $stats['dashboard_total'] += $line['line_total'];

                    continue;
                }

                $kept[] = $line;
            }

            $invoices[$number]['lines'] = $kept;
        }

        return array_filter($invoices, fn (array $invoice): bool => $invoice['lines'] !== []);
    }

    /**
     * The raw export of the Java database (one sheet per table), converted
     * here exactly like finance:java-sales-export does.
     *
     * @param  list<string>  $excludedSections
     * @param  array<string, mixed>  $stats
     * @return list<array{row: int, cells: list<mixed>}>
     */
    private function rawRows(XlsxStreamReader $workbook, array $excludedSections, ?CarbonInterface $newCurrencyFrom, array &$stats): array
    {
        $exporter = new JavaSalesExporter;
        $rows = $exporter->rowsFromWorkbook($workbook, $excludedSections, $newCurrencyFrom);

        if ($exporter->currencyProblem !== null) {
            $this->errors[] = $exporter->currencyProblem;
        }

        $stats['excluded_lines'] = $exporter->stats['excluded_lines'];
        $stats['excluded_total'] = (int) round($exporter->stats['excluded_total']);

        // No Excel row to point at: number the generated rows instead.
        return array_map(
            fn (array $cells, int $index): array => ['row' => $index + 1, 'cells' => $cells],
            $rows,
            array_keys($rows),
        );
    }

    /**
     * The converted sales sheet (JavaSalesSheet layout, headers on row 2).
     *
     * @return list<array{row: int, cells: list<mixed>}>|null null when the file is not this template
     */
    private function sheetRows(XlsxStreamReader $workbook): ?array
    {
        $sheet = $workbook->firstSheet();

        if ($sheet === null || array_slice($workbook->headers($sheet, 2), 0, count(JavaSalesSheet::HEADERS)) !== JavaSalesSheet::HEADERS) {
            return null;
        }

        $rows = [];

        foreach ($workbook->rows($sheet, 2) as $rowNumber => $values) {
            $cells = array_map(
                fn (mixed $value): mixed => is_string($value) ? (trim($value) === '' ? null : trim($value)) : $value,
                array_values(array_slice($values, 0, count(JavaSalesSheet::HEADERS)))
            );

            if (array_filter($cells, fn ($value) => $value !== null) === []) {
                continue;
            }

            if (array_filter($cells, fn ($value) => is_string($value) && str_contains($value, JavaSalesSheet::EXAMPLE_MARKER)) !== []) {
                continue;
            }

            $rows[] = ['row' => $rowNumber, 'cells' => $cells];
        }

        return $rows;
    }

    /**
     * @param  list<array{row: int, cells: list<mixed>}>  $rows
     * @return array<string, array{date: Carbon, lines: list<array{section: ?string, name: string, quantity: int, unit_price: int, line_total: int}>}>
     */
    private function parse(array $rows): array
    {
        $invoices = [];

        foreach ($rows as $row) {
            [$number, $date, $section, $name, $quantity, $unitPrice, $total] = array_pad($row['cells'], 7, null);
            $line = $row['row'];

            if (! is_numeric($number) || (int) $number < 1) {
                $this->errors[] = "سطر {$line}: رقم الفاتورة القديمة فارغ أو غير صحيح.";

                continue;
            }

            if ($name === null || trim((string) $name) === '') {
                $this->errors[] = "سطر {$line}: اسم المادة فارغ.";

                continue;
            }

            $parsedDate = $this->toDate($date, $line);
            $quantity = $this->toNumber($quantity, $line, 'الكمية');
            $unitPrice = $this->toNumber($unitPrice, $line, 'سعر الوحدة');
            $total = $this->toNumber($total, $line, 'الإجمالي');

            if ($parsedDate === null || $quantity === null || $unitPrice === null || $total === null) {
                continue;
            }

            if ($quantity <= 0 || $unitPrice < 0 || $total < 0) {
                $this->errors[] = "سطر {$line}: الكمية يجب أن تكون أكبر من صفر والمبالغ غير سالبة.";

                continue;
            }

            $key = (string) (int) $number;
            $invoices[$key] ??= ['date' => $parsedDate, 'lines' => []];
            $invoices[$key]['lines'][] = [
                'section' => $section !== null ? $this->normalizeName((string) $section) : null,
                'name' => $this->normalizeName((string) $name),
                'quantity' => (int) round($quantity),
                'unit_price' => (int) round($unitPrice),
                'line_total' => (int) round($total),
            ];
        }

        return $invoices;
    }

    /**
     * Imports are in the new currency (old = new x 100). A file exported
     * without the conversion would make every amount 100x too big.
     *
     * @param  array<string, array{lines: list<array{unit_price: int}>}>  $invoices
     */
    private function assertNewCurrency(array $invoices): void
    {
        $prices = [];

        foreach ($invoices as $invoice) {
            foreach ($invoice['lines'] as $line) {
                if ($line['unit_price'] > 0) {
                    $prices[] = $line['unit_price'];
                }
            }
        }

        if ($prices === []) {
            return;
        }

        sort($prices);
        $median = $prices[intdiv(count($prices), 2)];

        if ($median > self::OLD_CURRENCY_MEDIAN) {
            $this->errors[] = "المبالغ تبدو بالليرة القديمة (متوسط سعر المادة {$median}) — "
                .'يجب أن يكون الملف بالليرة الجديدة. أعد إنشاءه بأمر التحويل ولا تعدّل المبالغ.';
        }
    }

    /**
     * @param  array<string, array{date: Carbon, lines: list<array{section: ?string, name: string, quantity: int, unit_price: int, line_total: int}>}>  $invoices
     * @param  array<string, mixed>  $stats
     * @return array<string, mixed>
     */
    private function save(array $invoices, int $centerId, ?int $userId, array $stats): array
    {
        $items = $this->resolveItems($invoices, $centerId, $userId, $stats);

        $existing = Invoice::query()
            ->where('center_id', $centerId)
            ->where('legacy_key', 'like', self::INVOICE_KEY_PREFIX.'%')
            ->withCount('items')
            ->get()
            ->keyBy('legacy_key');

        $now = now();

        foreach ($invoices as $number => $invoice) {
            $key = self::INVOICE_KEY_PREFIX.$number;
            $total = array_sum(array_column($invoice['lines'], 'line_total'));
            $previous = $existing->get($key);

            if ($previous !== null) {
                if ((int) $previous->total === $total && (int) $previous->items_count === count($invoice['lines'])) {
                    $stats['invoices_skipped']++;

                    continue;
                }

                // Only this importer writes "java:" invoices, with no stock
                // movements or shift: replacing one rewrites history only.
                $previous->items()->delete();
                $previous->delete();
                $stats['invoices_replaced']++;
            } else {
                $stats['invoices_created']++;
            }

            $date = $invoice['date'];

            $model = Invoice::create([
                'center_id' => $centerId,
                'user_id' => $userId,
                'number' => Invoice::nextNumberFor($centerId),
                'status' => InvoiceStatus::Paid,
                'beneficiary_name' => 'مبيعات النظام القديم',
                'discount' => 0,
                'total' => $total,
                'note' => "مستوردة من نظام الجافا (فاتورة قديمة رقم {$number})",
                'legacy_key' => $key,
                'created_at' => $date,
                'updated_at' => $date,
            ]);

            $lines = array_map(fn (array $line): array => [
                'invoice_id' => $model->id,
                'inventory_item_id' => $items[$line['name']],
                'service_id' => null,
                'quantity' => $line['quantity'],
                'unit_price' => $line['unit_price'],
                'line_total' => $line['line_total'],
                'created_at' => $date,
                'updated_at' => $now,
            ], $invoice['lines']);

            // Bulk insert: a center's history is tens of thousands of lines.
            foreach (array_chunk($lines, self::INSERT_CHUNK) as $chunk) {
                InvoiceItem::query()->insert($chunk);
            }

            $stats['lines'] += count($lines);
            $stats['total'] += $total;
            $stats['first'] = $stats['first'] === null || $date->lt($stats['first']) ? $date : $stats['first'];
            $stats['last'] = $stats['last'] === null || $date->gt($stats['last']) ? $date : $stats['last'];
        }

        $stats['first'] = $stats['first']?->toDateString();
        $stats['last'] = $stats['last']?->toDateString();

        return $stats;
    }

    /**
     * name => inventory_items.id for every item in the file, creating the
     * missing ones (inactive, last seen price as the sale price).
     *
     * @param  array<string, array{date: Carbon, lines: list<array{section: ?string, name: string, unit_price: int}>}>  $invoices
     * @param  array<string, mixed>  $stats
     * @return array<string, int>
     */
    private function resolveItems(array $invoices, int $centerId, ?int $userId, array &$stats): array
    {
        $latest = [];

        foreach ($invoices as $invoice) {
            foreach ($invoice['lines'] as $line) {
                $seen = $latest[$line['name']] ?? null;

                if ($seen === null || $invoice['date']->gte($seen['date'])) {
                    $latest[$line['name']] = [
                        'date' => $invoice['date'],
                        // A free (hospitality) line must not erase the real price.
                        'price' => $line['unit_price'] > 0 ? $line['unit_price'] : ($seen['price'] ?? 0),
                        'section' => $line['section'] ?? $seen['section'] ?? null,
                    ];
                }
            }
        }

        $ids = [];

        foreach (InventoryItem::query()->where('center_id', $centerId)->get(['id', 'name']) as $item) {
            $ids[$this->normalizeName($item->name)] ??= $item->id;
        }

        foreach ($latest as $name => $info) {
            if (isset($ids[$name])) {
                continue;
            }

            $ids[$name] = InventoryItem::create([
                'center_id' => $centerId,
                'user_id' => $userId,
                'name' => $name,
                // The old POS menu section, placed on the fixed list.
                'category' => InventoryCategory::fromLegacy($info['section'])->value,
                'sale_price' => $info['price'],
                'is_active' => false,
                'legacy_key' => self::ITEM_KEY_PREFIX.sha1($name),
            ])->id;

            $stats['items_created']++;
        }

        return $ids;
    }

    private function toDate(mixed $value, int $row): ?Carbon
    {
        if ($value === null) {
            $this->errors[] = "سطر {$row}: التاريخ فارغ.";

            return null;
        }

        if (is_numeric($value)) {
            return Carbon::instance(ExcelDate::excelToDateTimeObject((float) $value));
        }

        try {
            return Carbon::parse((string) $value);
        } catch (\Throwable) {
            $this->errors[] = "سطر {$row}: التاريخ \"{$value}\" غير صحيح (الصيغة: 2026-12-09).";

            return null;
        }
    }

    private function toNumber(mixed $value, int $row, string $field): ?float
    {
        if (is_numeric($value)) {
            return (float) $value;
        }

        $this->errors[] = $value === null
            ? "سطر {$row}: {$field} فارغ."
            : "سطر {$row}: {$field} يجب أن يكون رقماً (وجدت \"{$value}\").";

        return null;
    }

    private function normalizeName(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $name));
    }
}
