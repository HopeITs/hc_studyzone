<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\InventoryCategory;
use App\Models\CashShift;
use App\Models\Center;
use App\Models\Expense;
use App\Models\InventoryItem;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\LockedMonth;
use App\Models\StockMovement;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Wipes a center's cash shifts and stock movements so it can start over from a
 * fresh stock count (e.g. Aleppo, whose shifts and count were not real).
 *
 * - Shifts are deleted; their invoices and expenses stay as they are (paid,
 *   counted in the finance report) but no longer point at a shift.
 * - Every stock movement of the center is deleted, so each item's stock is 0.
 *   The items themselves are kept, ready for the new count ("تسوية جرد").
 * - With --buffet-from, the food and drink lines sold from the dashboard
 *   since that date are deleted too, because those sales come from the Java
 *   import instead. An invoice left with no line is deleted; one that still
 *   has other lines (admissions, printing...) keeps them, with its total
 *   recomputed. Imported invoices (legacy_key: Java, old system) and every
 *   other line are never touched.
 * - Expenses and items are never deleted.
 *
 * Without --force only a preview is shown. With --force a JSON backup of
 * every deleted row is written to storage/app/center-resets first.
 */
class ResetCenterShiftsAndStock extends Command
{
    private const FOOD_AND_DRINK = [
        InventoryCategory::HotDrinks,
        InventoryCategory::ColdDrinks,
        InventoryCategory::Food,
    ];

    protected $signature = 'finance:reset-center
        {center : Center id}
        {--buffet-from= : Also delete the food and drink lines sold from the dashboard on or after this date (YYYY-MM-DD)}
        {--force : Apply the reset (without it, only a preview is shown)}';

    protected $description = 'Delete a center\'s cash shifts and stock movements (stock back to 0) to start from a new count';

    public function handle(): int
    {
        $center = Center::find((int) $this->argument('center'));

        if (! $center) {
            $this->error('Center not found.');

            return self::FAILURE;
        }

        $shifts = CashShift::query()->where('center_id', $center->id)->orderBy('id')->get();
        $shiftIds = $shifts->pluck('id')->all();
        $movements = StockMovement::query()->where('center_id', $center->id)->orderBy('id')->get();

        $invoiceLinks = Invoice::query()->whereIn('shift_id', $shiftIds)->pluck('shift_id', 'id');
        $expenseLinks = Expense::query()->whereIn('shift_id', $shiftIds)->pluck('shift_id', 'id');

        $buffetFrom = $this->option('buffet-from')
            ? Carbon::parse($this->option('buffet-from'))->startOfDay()
            : null;
        [$buffetLines, $keptLines] = $buffetFrom
            ? $this->dashboardStockLines($center->id, $buffetFrom)
            : [collect(), collect()];
        [$invoicesToDelete, $invoicesToTrim] = $this->splitInvoices($buffetLines);

        $this->info('Center: '.$center->name.' (#'.$center->id.')');
        $this->table(['What', 'Count', 'From', 'To'], [
            ['Shifts to delete', $shifts->count(), $shifts->min('opened_at'), $shifts->max('opened_at')],
            ['  of them still open', $shifts->filter(fn (CashShift $s) => $s->isOpen())->count(), '', ''],
            ['Invoices unlinked from a shift (kept)', $invoiceLinks->count(), '', ''],
            ['Expenses unlinked from a shift (kept)', $expenseLinks->count(), '', ''],
            ['Stock movements to delete', $movements->count(), $movements->min('created_at'), $movements->max('created_at')],
        ]);

        $byType = $movements->groupBy(fn (StockMovement $m) => $m->type->value)
            ->map(fn ($rows, $type) => [$type, $rows->count(), $rows->sum('quantity')])
            ->values()->all();

        if ($byType !== []) {
            $this->table(['Movement type', 'Rows', 'Total quantity'], $byType);
        }

        $itemsWithStock = InventoryItem::query()->where('center_id', $center->id)->count();
        $this->line("Inventory items kept: {$itemsWithStock} (their stock becomes 0).");

        if ($buffetFrom) {
            $this->table(['Food and drink sold from the dashboard since '.$buffetFrom->toDateString(), 'Count', 'Amount'], [
                ['Invoice lines to delete', $buffetLines->count(), $buffetLines->sum('line_total')],
                ['  invoices deleted (only food and drink)', $invoicesToDelete->count(), ''],
                ['  invoices kept without their food and drink', $invoicesToTrim->count(), ''],
            ]);

            $this->listAffectedInvoices($invoicesToTrim, $invoicesToDelete);

            if ($keptLines->isNotEmpty()) {
                $this->line('Other stock items sold from the dashboard since then, kept (not food or drink):');
                $this->table(['Item', 'Category', 'Lines', 'Amount'], $keptLines
                    ->groupBy('inventory_item_id')
                    ->map(fn (Collection $rows) => [
                        $rows->first()->inventoryItem?->name,
                        $rows->first()->inventoryItem?->category,
                        $rows->count(),
                        $rows->sum('line_total'),
                    ])->values()->all());
            }
        }

        $lockedMonths = collect([
            ...$shifts->pluck('opened_at'),
            ...$movements->pluck('created_at'),
            ...$buffetLines->map(fn (InvoiceItem $line) => $line->invoice->created_at),
        ])->filter()
            ->map(fn ($date) => Carbon::parse($date)->format('Y-m'))
            ->unique()
            ->filter(fn (string $month) => LockedMonth::isLocked(Carbon::parse($month.'-01')))
            ->values();

        if ($lockedMonths->isNotEmpty()) {
            $this->error('Some rows are in a locked month: '.$lockedMonths->implode(', ').'. Unlock those months first, then run again.');

            return self::FAILURE;
        }

        if (! $this->option('force')) {
            $this->warn('Preview only. Nothing was changed. Run again with --force to apply.');

            return self::SUCCESS;
        }

        $backupPath = storage_path('app/center-resets/center-'.$center->id.'-'.now()->format('Y-m-d_His').'.json');
        File::ensureDirectoryExists(dirname($backupPath));
        File::put($backupPath, json_encode([
            'center_id' => $center->id,
            'made_at' => now()->toDateTimeString(),
            'cash_shifts' => DB::table((new CashShift)->getTable())->whereIn('id', $shiftIds)->get(),
            'stock_movements' => DB::table((new StockMovement)->getTable())->where('center_id', $center->id)->get(),
            'invoice_shift_links' => $invoiceLinks,
            'expense_shift_links' => $expenseLinks,
            'buffet_from' => $buffetFrom?->toDateString(),
            'invoices_deleted' => DB::table((new Invoice)->getTable())->whereIn('id', $invoicesToDelete)->get(),
            'invoices_trimmed' => DB::table((new Invoice)->getTable())->whereIn('id', $invoicesToTrim)->get(),
            'invoice_items_deleted' => DB::table((new InvoiceItem)->getTable())->whereIn('id', $buffetLines->pluck('id'))->get(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        DB::transaction(function () use ($center, $shiftIds, $buffetLines, $invoicesToDelete, $invoicesToTrim): void {
            Invoice::query()->whereIn('shift_id', $shiftIds)->update(['shift_id' => null]);
            Expense::query()->whereIn('shift_id', $shiftIds)->update(['shift_id' => null]);
            CashShift::query()->whereIn('id', $shiftIds)->delete();
            StockMovement::query()->where('center_id', $center->id)->delete();

            InvoiceItem::query()->whereIn('id', $buffetLines->pluck('id'))->delete();
            Invoice::query()->whereIn('id', $invoicesToDelete)->delete();

            foreach (Invoice::query()->whereIn('id', $invoicesToTrim)->get() as $invoice) {
                Invoice::query()->whereKey($invoice->id)->update(['total' => $invoice->computeTotal()]);
            }
        });

        activity()
            ->performedOn($center)
            ->withProperties([
                'shifts_deleted' => count($shiftIds),
                'stock_movements_deleted' => $movements->count(),
                'buffet_from' => $buffetFrom?->toDateString(),
                'invoice_lines_deleted' => $buffetLines->count(),
                'invoices_deleted' => $invoicesToDelete->count(),
                'invoices_trimmed' => $invoicesToTrim->count(),
                'backup' => $backupPath,
            ])
            ->log('Center shifts and stock reset (finance:reset-center)');

        $this->info('Done. Backup: '.$backupPath);

        return self::SUCCESS;
    }

    /**
     * Lines that sold a stock item straight from the dashboard (imported
     * invoices left out), split into food/drink and everything else.
     *
     * @return array{0: Collection<int, InvoiceItem>, 1: Collection<int, InvoiceItem>}
     */
    private function dashboardStockLines(int $centerId, Carbon $from): array
    {
        [$food, $other] = InvoiceItem::query()
            ->whereNotNull('inventory_item_id')
            ->whereHas('invoice', fn ($query) => $query
                ->where('center_id', $centerId)
                ->whereNull('legacy_key')
                ->where('created_at', '>=', $from))
            ->with(['inventoryItem:id,name,category', 'invoice:id,created_at'])
            ->orderBy('id')
            ->get()
            ->partition(fn (InvoiceItem $line): bool => in_array(
                InventoryCategory::fromLegacy($line->inventoryItem?->category),
                self::FOOD_AND_DRINK,
                true,
            ));

        return [$food->values(), $other->values()];
    }

    /**
     * Every invoice the buffet cleanup touches, with all its lines, so the
     * admissions sold together with food or drink can be checked by hand.
     *
     * @param  Collection<int, int>  $trimmed
     * @param  Collection<int, int>  $deleted
     */
    private function listAffectedInvoices(Collection $trimmed, Collection $deleted): void
    {
        $invoices = Invoice::query()
            ->whereIn('id', $trimmed->merge($deleted))
            ->with(['items.inventoryItem:id,name,category', 'items.service:id,name'])
            ->orderBy('created_at')
            ->get();

        if ($invoices->isEmpty()) {
            return;
        }

        $rows = fn (Collection $list): array => $list->map(fn (Invoice $invoice) => [
            $invoice->number,
            $invoice->created_at?->format('Y-m-d H:i'),
            $invoice->beneficiary_name,
            $invoice->status->value,
            $invoice->total,
            $invoice->items->map(fn (InvoiceItem $line) => sprintf(
                '%s %s × %d = %d',
                in_array(InventoryCategory::fromLegacy($line->inventoryItem?->category), self::FOOD_AND_DRINK, true) ? '[x]' : '[ ]',
                $line->inventoryItem?->name ?? $line->service?->name ?? '?',
                $line->quantity,
                $line->line_total,
            ))->implode("\n"),
        ])->values()->all();

        $headers = ['Invoice #', 'Date', 'Beneficiary', 'Status', 'Total', 'Lines ([x] = deleted)'];
        [$mixed, $buffetOnly] = $invoices->partition(fn (Invoice $invoice) => $trimmed->contains($invoice->id));

        if ($mixed->isNotEmpty()) {
            $this->line('Invoices with food or drink AND other lines (admission, printing...): only the [x] lines go:');
            $this->table($headers, $rows($mixed));
        }

        if ($buffetOnly->isNotEmpty()) {
            $this->line('Invoices with only food or drink: deleted whole:');
            $this->table($headers, $rows($buffetOnly));
        }
    }

    /**
     * Invoices whose every line is deleted go away; the others only lose
     * their food and drink lines.
     *
     * @param  Collection<int, InvoiceItem>  $lines
     * @return array{0: Collection<int, int>, 1: Collection<int, int>}
     */
    private function splitInvoices(Collection $lines): array
    {
        $deleted = $lines->countBy('invoice_id');

        if ($deleted->isEmpty()) {
            return [collect(), collect()];
        }

        $all = InvoiceItem::query()
            ->whereIn('invoice_id', $deleted->keys())
            ->selectRaw('invoice_id, count(*) as line_count')
            ->groupBy('invoice_id')
            ->pluck('line_count', 'invoice_id');

        [$whole, $partial] = $deleted->keys()
            ->partition(fn ($id): bool => (int) $all[$id] === $deleted[$id]);

        return [$whole->values(), $partial->values()];
    }
}
