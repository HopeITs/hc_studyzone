<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\JavaSaleLine;
use App\Support\XlsxStreamReader;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\ConnectionInterface;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * Reads the sales of one Java desktop POS database (one center per file:
 * TBL_Mouvment = invoice header; TBL_MouvmentLineHistory = sold lines;
 * TBL_Item = items, whose parent "main" item is the menu section) and turns
 * them into JavaSalesSheet rows, grouped per (invoice, item, unit price).
 *
 * Two sources: the attached SQL Server database, or a raw Excel export of
 * its tables (one sheet per table, as converted at the centers).
 *
 * Currency: the app stores the new currency (old = new x 100). Lines of
 * invoices dated before $newCurrencyFrom are divided by 100; with no date
 * every line is old currency. A center whose POS switched to the new pound
 * midway (Homs 2: 2026-07-01) needs that date, so a switch found in the
 * data while no date was given is reported (see $detectedSwitch).
 */
class JavaSalesExporter
{
    public const CURRENCY_DIVISOR = 100;

    /**
     * Sections whose lines are entry (admission) fees by default: the
     * dashboard already records those as student entries. Either name covers
     * every spelling of the section (دخوليات, ...): see JavaSaleLine.
     */
    public const ENTRY_SECTIONS = ['دخولية', 'entries'];

    public const SHEET_ITEMS = 'TBL_Item';

    public const SHEET_INVOICES = 'TBL_Mouvment';

    public const SHEET_LINES = 'TBL_MouvmentLineHistory';

    /** Prices this many times lower than the week before mean a currency switch. */
    private const SWITCH_RATIO = 20;

    /** Working days compared on each side of a candidate switch day. */
    private const SWITCH_WINDOW_DAYS = 7;

    /** @var array{invoices: int, rows: int, lines: int, total: float, excluded_lines: int, excluded_total: float, first: ?string, last: ?string} */
    public array $stats = [];

    /** First day whose prices are already in the new currency, found in the data. */
    public ?string $detectedSwitch = null;

    /** Set when the given switch date does not match the data (explains why). */
    public ?string $currencyProblem = null;

    /**
     * @param  list<string>  $excludedSections
     * @return list<array{0: int, 1: string, 2: ?string, 3: string, 4: int, 5: float, 6: float}>
     */
    public function rows(ConnectionInterface $legacy, array $excludedSections = self::ENTRY_SECTIONS, ?CarbonInterface $newCurrencyFrom = null): array
    {
        $items = [];

        foreach ($legacy->select('SELECT item_id, item_parent_id, '.$this->text($legacy, 'item_name').' AS item_name FROM TBL_Item') as $row) {
            $items[] = ['item_id' => $row->item_id, 'item_parent_id' => $row->item_parent_id, 'item_name' => $this->decode($legacy, $row->item_name)];
        }

        $invoiceDates = [];

        foreach ($legacy->select('SELECT mov_id, mov_date_open FROM TBL_Mouvment') as $row) {
            $invoiceDates[(int) $row->mov_id] = $row->mov_date_open;
        }

        $lines = (function () use ($legacy) {
            foreach ($legacy->table('TBL_MouvmentLineHistory')
                ->select(['lin_mov_header_id', 'lin_item_id', 'lin_date', 'lin_quantity', 'lin_total_amount'])
                ->orderBy('lin_mov_header_id')
                ->cursor() as $row) {
                yield (array) $row;
            }
        })();

        return $this->build($items, $invoiceDates, $lines, $excludedSections, $newCurrencyFrom);
    }

    public static function isRawWorkbook(XlsxStreamReader $workbook): bool
    {
        return $workbook->hasSheet(self::SHEET_ITEMS)
            && $workbook->hasSheet(self::SHEET_INVOICES)
            && $workbook->hasSheet(self::SHEET_LINES);
    }

    /**
     * @param  list<string>  $excludedSections
     * @return list<array{0: int, 1: string, 2: ?string, 3: string, 4: int, 5: float, 6: float}>
     */
    public function rowsFromWorkbook(XlsxStreamReader $workbook, array $excludedSections = self::ENTRY_SECTIONS, ?CarbonInterface $newCurrencyFrom = null): array
    {
        $invoiceDates = [];

        foreach ($workbook->rows(self::SHEET_INVOICES) as $row) {
            $invoiceDates[(int) $row['mov_id']] = $row['mov_date_open'] ?? null;
        }

        return $this->build(
            iterator_to_array($workbook->rows(self::SHEET_ITEMS), false),
            $invoiceDates,
            $workbook->rows(self::SHEET_LINES),
            $excludedSections,
            $newCurrencyFrom,
        );
    }

    /**
     * @param  iterable<array<string, mixed>>  $itemRows  item_id, item_parent_id, item_name
     * @param  array<int, mixed>  $invoiceDates  mov_id => mov_date_open
     * @param  iterable<array<string, mixed>>  $lines  lin_mov_header_id, lin_item_id, lin_date, lin_quantity, lin_total_amount
     * @param  list<string>  $excludedSections
     * @return list<array{0: int, 1: string, 2: ?string, 3: string, 4: int, 5: float, 6: float}>
     */
    private function build(iterable $itemRows, array $invoiceDates, iterable $lines, array $excludedSections, ?CarbonInterface $newCurrencyFrom): array
    {
        $items = $this->items($itemRows);
        $switchDay = $newCurrencyFrom?->toDateString();

        $this->stats = [
            'invoices' => 0, 'rows' => 0, 'lines' => 0, 'total' => 0.0,
            'excluded_lines' => 0, 'excluded_total' => 0.0, 'first' => null, 'last' => null,
        ];
        $this->detectedSwitch = null;

        $groups = [];
        $dates = [];
        $excluded = []; // item id => left out
        $dailyPrices = [];

        foreach ($lines as $line) {
            $quantity = (float) $line['lin_quantity'];

            if ($quantity <= 0) {
                continue;
            }

            $invoice = (int) $line['lin_mov_header_id'];
            $dates[$invoice] ??= $this->toDate($invoiceDates[$invoice] ?? $line['lin_date']);
            $date = $dates[$invoice];
            $day = $date->toDateString();
            $total = (float) $line['lin_total_amount'];

            $item = $items[(int) $line['lin_item_id']] ?? ['name' => 'مادة محذوفة #'.$line['lin_item_id'], 'section' => null];
            $isOld = $switchDay === null || $day < $switchDay;
            $converted = $isOld ? $total / self::CURRENCY_DIVISOR : $total;

            if ($total > 0) {
                $dailyPrices[$day][] = $total / $quantity;
            }

            $itemId = (int) $line['lin_item_id'];
            $excluded[$itemId] ??= JavaSaleLine::isExcluded($item['section'], $item['name'], $excludedSections);

            if ($excluded[$itemId]) {
                $this->stats['excluded_lines']++;
                $this->stats['excluded_total'] += $converted;

                continue;
            }

            // Grouped per unit price as sold (in the file's own currency).
            $key = $invoice."\x1F".$line['lin_item_id']."\x1F".round($total / $quantity, 4);

            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'invoice' => $invoice, 'date' => $date, 'section' => $item['section'], 'name' => $item['name'],
                    'quantity' => 0.0, 'total' => 0.0, 'divisor' => $isOld ? self::CURRENCY_DIVISOR : 1,
                ];
            }

            $groups[$key]['quantity'] += $quantity;
            $groups[$key]['total'] += $total;
            $this->stats['lines']++;
            $this->stats['total'] += $converted;
        }

        $this->detectedSwitch = $this->detectSwitch($dailyPrices);

        uasort($groups, fn (array $a, array $b): int => [$a['invoice'], $a['name']] <=> [$b['invoice'], $b['name']]);

        $rows = [];
        $invoices = [];

        foreach ($groups as $group) {
            $quantity = (int) round($group['quantity']);
            $date = $group['date']->format('Y-m-d H:i');

            $rows[] = [
                $group['invoice'],
                $date,
                $group['section'],
                $group['name'],
                $quantity,
                round($group['total'] / $group['quantity'] / $group['divisor'], 2),
                round($group['total'] / $group['divisor'], 2),
            ];

            $invoices[$group['invoice']] = true;
            $this->stats['first'] = $this->stats['first'] === null || $date < $this->stats['first'] ? $date : $this->stats['first'];
            $this->stats['last'] = $this->stats['last'] === null || $date > $this->stats['last'] ? $date : $this->stats['last'];
        }

        $this->stats['invoices'] = count($invoices);
        $this->stats['rows'] = count($rows);
        $this->stats['total'] = round($this->stats['total'], 2);
        $this->stats['excluded_total'] = round($this->stats['excluded_total'], 2);
        $this->currencyProblem = $this->checkSwitch($switchDay);

        return $rows;
    }

    /**
     * The day the POS prices were re-entered in the new pound, if any.
     *
     * Prices drift up slowly with inflation (Homs 2: 200 old in 2022, 6000
     * in mid-2026, then 60 new), so no single price level separates the two
     * currencies. A switch is instead a sudden drop: the day where the
     * typical price of the week after is SWITCH_RATIO times below the week
     * before. The sharpest such drop wins.
     *
     * @param  array<string, list<float>>  $dailyPrices
     */
    private function detectSwitch(array $dailyPrices): ?string
    {
        ksort($dailyPrices);
        $days = array_keys($dailyPrices);
        $medians = array_map(fn (array $prices): float => $this->median($prices), array_values($dailyPrices));
        $count = count($medians);
        $window = self::SWITCH_WINDOW_DAYS;

        $best = null;
        $bestRatio = (float) self::SWITCH_RATIO;
        $level = 0.0;

        for ($i = $window; $i <= $count - $window; $i++) {
            $before = $this->median(array_slice($medians, $i - $window, $window));
            $after = $this->median(array_slice($medians, $i, $window));

            if ($after > 0 && $before / $after > $bestRatio) {
                // Midway (geometrically) between the two price levels.
                [$best, $bestRatio, $level] = [$i, $before / $after, sqrt($before * $after)];
            }
        }

        if ($best === null) {
            return null;
        }

        // The windows only locate the drop within a few days: the switch is
        // the first nearby day that, with the next ones, is below the midway level.
        for ($j = max(0, $best - $window); $j <= min($count - 1, $best + $window); $j++) {
            if ($this->median(array_slice($medians, $j, 3)) < $level && $medians[$j] < $level) {
                return $days[$j];
            }
        }

        return $days[$best];
    }

    /**
     * Compares the given switch date with the one found in the data. A few
     * days apart is tolerated (quiet days, holidays around the switch).
     */
    private function checkSwitch(?string $given): ?string
    {
        $found = $this->detectedSwitch;

        if ($given === null && $found !== null) {
            return "الأسعار في الملف تنخفض 100 مرة تقريباً ابتداءً من {$found}: يبدو أن برنامج الجافا صار بالليرة الجديدة من هذا اليوم. "
                .'أدخل هذا التاريخ كبداية لليرة الجديدة.';
        }

        if ($given !== null && $found === null && $given > ($this->stats['first'] ?? '') && $given <= substr((string) $this->stats['last'], 0, 10)) {
            return "لا يظهر في الملف أي تحول للعملة قرب {$given}: كل الأسعار بنفس العملة. "
                .'اترك تاريخ بداية الليرة الجديدة فارغاً إذا كانت كل المبالغ قديمة.';
        }

        if ($given !== null && $found !== null && abs(Carbon::parse($given)->diffInDays(Carbon::parse($found))) > 7) {
            return "تاريخ بداية الليرة الجديدة ({$given}) لا يطابق الملف: الأسعار تنخفض 100 مرة ابتداءً من {$found}.";
        }

        return null;
    }

    /** @param  list<float>  $values */
    private function median(array $values): float
    {
        sort($values);

        return $values === [] ? 0.0 : (float) $values[intdiv(count($values), 2)];
    }

    /**
     * item_id => [name, section]. The section is the name of the item's
     * parent "main" item (the POS menu group: مشروبات ساخنة, حلويات, ...).
     *
     * @param  iterable<array<string, mixed>>  $rows
     * @return array<int, array{name: string, section: ?string}>
     */
    private function items(iterable $rows): array
    {
        $names = [];
        $parents = [];

        foreach ($rows as $row) {
            $names[(int) $row['item_id']] = $this->normalize((string) ($row['item_name'] ?? ''));
            $parents[(int) $row['item_id']] = (int) ($row['item_parent_id'] ?? -1);
        }

        $items = [];

        foreach ($names as $id => $name) {
            $items[$id] = ['name' => $name !== '' ? $name : 'مادة #'.$id, 'section' => $names[$parents[$id]] ?? null];
        }

        return $items;
    }

    /** Excel serial numbers (raw sheets) or date strings (SQL Server). */
    private function toDate(mixed $value): CarbonInterface
    {
        if (is_numeric($value)) {
            return Carbon::instance(ExcelDate::excelToDateTimeObject((float) $value));
        }

        return Carbon::parse((string) $value);
    }

    /**
     * Over PDO ODBC, SQL Server nvarchar text arrives in the ANSI code page
     * (Arabic becomes "?"), so it is read as raw UTF-16 bytes instead.
     */
    private function text(ConnectionInterface $legacy, string $column): string
    {
        return $this->isSqlServer($legacy) ? "CAST({$column} AS varbinary(max))" : $column;
    }

    private function decode(ConnectionInterface $legacy, mixed $value): string
    {
        $value = (string) ($value ?? '');

        if (! $this->isSqlServer($legacy) || $value === '') {
            return $value;
        }

        // pdo_odbc hands binary columns over as a hex string.
        $bytes = ctype_xdigit($value) && strlen($value) % 2 === 0 ? (string) hex2bin($value) : $value;

        return mb_convert_encoding($bytes, 'UTF-8', 'UTF-16LE');
    }

    private function isSqlServer(ConnectionInterface $legacy): bool
    {
        // The 'legacy' connection uses the custom odbc_sqlsrv driver
        // (see AppServiceProvider); getDriverName() reports the config value.
        return in_array($legacy->getDriverName(), ['sqlsrv', 'odbc_sqlsrv'], true);
    }

    private function normalize(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $name));
    }
}
