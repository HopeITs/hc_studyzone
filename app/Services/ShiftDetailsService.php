<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Models\CashShift;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\StudentEntry;
use App\Models\StudentSubscription;
use App\Support\MonthlySubscription;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Everything a cash shift counts, row by row, and how it differs from the
 * financial report of the same center on the shift's days.
 */
class ShiftDetailsService
{
    public function __construct(protected FinanceReportService $reports) {}

    /**
     * @return array{
     *     archive: array<string, mixed>,
     *     invoices: Collection<int, Invoice>,
     *     entries: Collection<int, StudentEntry>,
     *     subscriptions: Collection<int, StudentSubscription>,
     *     expenses: Collection<int, Expense>,
     *     totals: array{invoices: int, admissions: int, subscriptions: int, expenses: int},
     *     changed_after_close: int
     * }
     */
    public function details(CashShift $shift): array
    {
        $totals = [
            'invoices' => $shift->computed_invoice_income,
            'admissions' => $shift->computed_admission_fees,
            'subscriptions' => $shift->computed_subscription_income,
            'expenses' => $shift->computed_expenses,
        ];

        $net = $totals['invoices'] + $totals['admissions'] + $totals['subscriptions'] - $totals['expenses'];

        return [
            'archive' => $this->reports->materialsArchive(['shift' => $shift]),
            'invoices' => $shift->countedInvoices()
                ->with(['items.inventoryItem', 'items.service', 'user'])
                ->oldest()
                ->get(),
            'entries' => $shift->countedEntries()->with('student')->oldest('entry_time')->get(),
            'subscriptions' => $this->hasSubscriptions()
                ? $shift->countedSubscriptions()->with('student')->oldest()->get()
                : collect(),
            'expenses' => $shift->expenses()->with('user')->oldest()->get(),
            'totals' => $totals,
            // A closed shift keeps the amounts of its closing; a later cancellation
            // or edit changes the rows below but not them.
            'changed_after_close' => $shift->isOpen()
                ? 0
                : $net - ((int) $shift->cash_income - (int) $shift->expenses_total),
        ];
    }

    /**
     * The shift beside the financial report of its center and days, and every
     * paid row that is in only one of the two, which explains the difference.
     *
     * @return array{
     *     from: string, to: string,
     *     lines: list<array{key: string, shift: int, report: int}>,
     *     rows: list<object{kind: string, at: string, description: string, side: string, shift_id: ?int, amount: int}>
     * }
     */
    public function comparison(CashShift $shift): array
    {
        [$from, $to] = $this->days($shift);

        $filters = ['from' => $from, 'to' => $to, 'center_ids' => [(int) $shift->center_id]];
        $report = $this->reports->unifiedTotals($filters);

        $reportAdmissions = 0;

        foreach (FinanceReportService::ADMISSION_CATEGORIES as $category) {
            $reportAdmissions += $this->reports->unifiedTotals($filters + ['category' => $category])['income'];
        }

        $invoices = $shift->computed_invoice_income;
        $admissions = $shift->computed_admission_fees + $shift->computed_subscription_income;
        $expenses = $shift->computed_expenses;

        return [
            'from' => $from,
            'to' => $to,
            'lines' => [
                ['key' => 'invoices', 'shift' => $invoices, 'report' => $report['income'] - $reportAdmissions],
                ['key' => 'admissions', 'shift' => $admissions, 'report' => $reportAdmissions],
                ['key' => 'expenses', 'shift' => $expenses, 'report' => $report['expenses']],
                ['key' => 'net', 'shift' => $invoices + $admissions - $expenses, 'report' => $report['net']],
            ],
            'rows' => $this->differences($shift, $from, $to),
        ];
    }

    /** The visit's admission fee that counts as income: the rule the shift and the report share. */
    public static function entryFee(StudentEntry $entry): int
    {
        return (int) $entry->daily_admission_fee
            + ($entry->monthly_status === MonthlySubscription::CHARGED ? (int) $entry->monthly_admission_fee : 0);
    }

    /** @return array{0: string, 1: string} */
    protected function days(CashShift $shift): array
    {
        $end = $shift->closed_at ?? ($shift->is_backdated ? $shift->opened_at : now());

        return [$shift->opened_at->toDateString(), $end->toDateString()];
    }

    /** @return list<object> */
    protected function differences(CashShift $shift, string $from, string $to): array
    {
        $centerId = (int) $shift->center_id;
        $start = $from.' 00:00:00';
        $end = $to.' 23:59:59';

        $rows = $this->onlyInOne(
            'invoices',
            $shift->countedInvoices()->get(),
            Invoice::query()
                ->where('center_id', $centerId)
                ->where('status', InvoiceStatus::Paid->value)
                ->whereBetween('created_at', [$start, $end])
                ->get(),
            fn (Invoice $invoice): array => [
                $invoice->created_at->format('Y-m-d H:i'),
                '#'.$invoice->number.' — '.$invoice->beneficiary_name,
                (int) $invoice->total,
                $invoice->shift_id,
            ],
        )->concat($this->onlyInOne(
            'admissions',
            $shift->countedEntries()->with('student')->get(),
            StudentEntry::query()
                ->with('student')
                ->where('center_id', $centerId)
                ->whereBetween('entry_time', [$start, $end])
                ->get(),
            fn (StudentEntry $entry): array => [
                $entry->entry_time->format('Y-m-d H:i'),
                $entry->student?->getFilamentName() ?? '—',
                self::entryFee($entry),
                null,
            ],
        ))->concat($this->onlyInOne(
            'expenses',
            $shift->expenses()->get(),
            Expense::query()
                ->where('center_id', $centerId)
                ->whereBetween('date', [$from, $to])
                ->get(),
            fn (Expense $expense): array => [
                $expense->date->format('Y-m-d'),
                (string) $expense->payee,
                (int) $expense->amount,
                $expense->shift_id,
            ],
        ));

        if ($this->hasSubscriptions()) {
            $rows = $rows->concat($this->onlyInOne(
                'subscriptions',
                $shift->countedSubscriptions()->with('student')->get(),
                StudentSubscription::query()
                    ->with('student')
                    ->where('center_id', $centerId)
                    ->whereBetween('starts_on', [$from, $to])
                    ->get(),
                fn (StudentSubscription $subscription): array => [
                    $subscription->starts_on->format('Y-m-d'),
                    $subscription->student?->getFilamentName() ?? '—',
                    (int) $subscription->amount,
                    null,
                ],
            ));
        }

        return $rows->sortBy('at')->values()->all();
    }

    /**
     * Rows with money that are in the shift or in the report, but not in both.
     *
     * @param  \Closure(mixed): array{0: string, 1: string, 2: int, 3: ?int}  $describe
     */
    protected function onlyInOne(string $kind, Collection $inShift, Collection $inReport, \Closure $describe): Collection
    {
        $row = function (mixed $model, string $side) use ($kind, $describe): object {
            [$at, $description, $amount, $shiftId] = $describe($model);

            return (object) [
                'kind' => $kind,
                'at' => $at,
                'description' => $description,
                'side' => $side,
                'shift_id' => $shiftId === null ? null : (int) $shiftId,
                'amount' => $amount,
            ];
        };

        return $inReport->whereNotIn('id', $inShift->modelKeys())->map(fn ($model) => $row($model, 'report'))->toBase()
            ->concat($inShift->whereNotIn('id', $inReport->modelKeys())->map(fn ($model) => $row($model, 'shift'))->toBase())
            ->reject(fn (object $row): bool => $row->amount === 0)
            ->values();
    }

    protected function hasSubscriptions(): bool
    {
        return Schema::hasTable('student_subscriptions');
    }
}
