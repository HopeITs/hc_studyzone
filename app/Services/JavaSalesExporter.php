<?php

declare(strict_types=1);

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Database\ConnectionInterface;

/**
 * Reads the sales of one Java desktop POS database (one center per file:
 * TBL_Mouvment = invoice header, usually one per working day;
 * TBL_MouvmentLineHistory = sold lines; TBL_Item = items, whose parent
 * "main" item is the menu section) and turns them into JavaSalesSheet rows.
 *
 * Lines are grouped per (invoice, item, unit price) and amounts are
 * converted to the new currency (old = new x 100). The legacy connection is
 * only ever read.
 */
class JavaSalesExporter
{
    public const CURRENCY_DIVISOR = 100;

    /**
     * Sections whose lines are entry (admission) fees: the dashboard already
     * records those as student entries, so they are left out by default.
     */
    public const ENTRY_SECTIONS = ['دخولية'];

    /** @var array{invoices: int, rows: int, lines: int, total: float, excluded_lines: int, excluded_total: float, first: ?string, last: ?string} */
    public array $stats = [];

    /**
     * @return list<array{0: int, 1: string, 2: ?string, 3: string, 4: int, 5: float, 6: float}>
     */
    public function rows(ConnectionInterface $legacy, bool $includeEntries = false): array
    {
        $items = $this->items($legacy);

        $this->stats = [
            'invoices' => 0, 'rows' => 0, 'lines' => 0, 'total' => 0.0,
            'excluded_lines' => 0, 'excluded_total' => 0.0, 'first' => null, 'last' => null,
        ];

        $lines = $legacy->select(
            'SELECT l.lin_mov_header_id AS mov_id, l.lin_item_id AS item_id,
                    COALESCE(m.mov_date_open, MIN(l.lin_date)) AS mov_date,
                    l.lin_total_amount / l.lin_quantity AS unit_price,
                    SUM(l.lin_quantity) AS quantity, SUM(l.lin_total_amount) AS total, COUNT(*) AS line_count
             FROM TBL_MouvmentLineHistory l
             LEFT JOIN TBL_Mouvment m ON m.mov_id = l.lin_mov_header_id
             WHERE l.lin_quantity > 0
             GROUP BY l.lin_mov_header_id, l.lin_item_id, m.mov_date_open, l.lin_total_amount / l.lin_quantity
             ORDER BY l.lin_mov_header_id, l.lin_item_id'
        );

        $rows = [];
        $invoices = [];

        foreach ($lines as $line) {
            $item = $items[(int) $line->item_id] ?? ['name' => 'مادة محذوفة #'.$line->item_id, 'section' => null];
            $total = (float) $line->total;

            if (! $includeEntries && in_array($item['section'], self::ENTRY_SECTIONS, true)) {
                $this->stats['excluded_lines'] += (int) $line->line_count;
                $this->stats['excluded_total'] += $total;

                continue;
            }

            $date = Carbon::parse((string) $line->mov_date)->format('Y-m-d H:i');

            $rows[] = [
                (int) $line->mov_id,
                $date,
                $item['section'],
                $item['name'],
                (int) round((float) $line->quantity),
                $this->convert((float) $line->unit_price),
                $this->convert($total),
            ];

            $invoices[(int) $line->mov_id] = true;
            $this->stats['lines'] += (int) $line->line_count;
            $this->stats['total'] += $total;
            $this->stats['first'] = $this->stats['first'] === null || $date < $this->stats['first'] ? $date : $this->stats['first'];
            $this->stats['last'] = $this->stats['last'] === null || $date > $this->stats['last'] ? $date : $this->stats['last'];
        }

        $this->stats['invoices'] = count($invoices);
        $this->stats['rows'] = count($rows);
        $this->stats['total'] = $this->convert($this->stats['total']);
        $this->stats['excluded_total'] = $this->convert($this->stats['excluded_total']);

        return $rows;
    }

    /**
     * item_id => [name, section]. The section is the name of the item's
     * parent "main" item (the POS menu group: مشروبات ساخنة, حلويات, ...).
     *
     * @return array<int, array{name: string, section: ?string}>
     */
    private function items(ConnectionInterface $legacy): array
    {
        $raw = $legacy->select(
            'SELECT item_id, item_parent_id, '.$this->text($legacy, 'item_name').' AS item_name FROM TBL_Item'
        );

        $names = [];
        $parents = [];

        foreach ($raw as $row) {
            $names[(int) $row->item_id] = $this->normalize($this->decode($legacy, $row->item_name));
            $parents[(int) $row->item_id] = (int) $row->item_parent_id;
        }

        $items = [];

        foreach ($names as $id => $name) {
            $items[$id] = ['name' => $name, 'section' => $names[$parents[$id]] ?? null];
        }

        return $items;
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

    private function convert(float $oldAmount): float
    {
        return round($oldAmount / self::CURRENCY_DIVISOR, 2);
    }
}
