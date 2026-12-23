<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\CashShift;
use App\Models\Center;
use App\Models\Expense;
use App\Models\InventoryItem;
use App\Models\Invoice;
use App\Models\LockedMonth;
use App\Models\StockMovement;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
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
 * - Invoices, expenses and items are never deleted.
 *
 * Without --force only a preview is shown. With --force a JSON backup of
 * every deleted row is written to storage/app/center-resets first.
 */
class ResetCenterShiftsAndStock extends Command
{
    protected $signature = 'finance:reset-center
        {center : Center id}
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

        $lockedMonths = collect([
            ...$shifts->pluck('opened_at'),
            ...$movements->pluck('created_at'),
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
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        DB::transaction(function () use ($center, $shiftIds): void {
            Invoice::query()->whereIn('shift_id', $shiftIds)->update(['shift_id' => null]);
            Expense::query()->whereIn('shift_id', $shiftIds)->update(['shift_id' => null]);
            CashShift::query()->whereIn('id', $shiftIds)->delete();
            StockMovement::query()->where('center_id', $center->id)->delete();
        });

        activity()
            ->performedOn($center)
            ->withProperties([
                'shifts_deleted' => count($shiftIds),
                'stock_movements_deleted' => $movements->count(),
                'backup' => $backupPath,
            ])
            ->log('Center shifts and stock reset (finance:reset-center)');

        $this->info('Done. Backup: '.$backupPath);

        return self::SUCCESS;
    }
}
