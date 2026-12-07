<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\Roles;
use App\Enums\UserPermission;
use App\Filament\Pages\FinancialReport;
use App\Models\Center;
use App\Services\FinanceReportService;
use App\Support\FinanceAccess;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The end-of-day summary on an 80mm receipt: what was sold (with quantities,
 * never names), the totals and the expenses, so the manager can match the
 * day against the cash and the receipts in hand.
 */
class FinanceDailySummaryController extends Controller
{
    public function __invoke(Request $request, FinanceReportService $reports): View
    {
        abort_unless(
            FinancialReport::canAccess() && FinanceAccess::permits(UserPermission::PrintFinancialReport),
            403,
        );

        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'center_ids' => ['nullable', 'array'],
            'center_ids.*' => ['integer'],
        ]);

        $from = $validated['from'] ?? now()->toDateString();
        $to = $validated['to'] ?? $from;
        $centerIds = FinancialReport::clampCenterIds($validated['center_ids'] ?? []);

        $filters = [
            'from' => $from,
            'to' => $to,
            'center_ids' => $centerIds,
        ];

        $user = Auth::user();

        $centersLabel = $centerIds === []
            ? __('reports.filters.all_centers')
            : ($user->role === Roles::CityAdmin() && ($validated['center_ids'] ?? []) === []
                ? __('reports.filters.all_city_centers')
                : Center::query()->whereIn('id', $centerIds)->orderBy('order')->pluck('name')->implode('، '));

        return view('finance.daily-summary', [
            'from' => $from,
            'to' => $to,
            'centersLabel' => $centersLabel,
            'archive' => $reports->materialsArchive($filters),
            'totals' => $reports->unifiedTotals($filters),
            'expenses' => $reports->unifiedRows(['movement' => 'expenses'] + $filters, 500)->items(),
            'user' => $user,
        ]);
    }
}
