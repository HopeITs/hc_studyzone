<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Filament\Resources\EntryResource;
use App\Models\EntryService;
use Illuminate\Contracts\View\View;

/**
 * An 80mm receipt for a student's visit: the admission fee, which is on no
 * invoice, and the services added on the entry screens. What was paid at the
 * point of sale has its own receipt and is left out.
 */
class EntryPrintController extends Controller
{
    public function __invoke(string $entry): View
    {
        // The scoped query keeps users to the visits of their own center or city.
        $entry = EntryResource::getEloquentQuery()
            ->with(['user', 'services.invoiceItem.invoice'])
            ->findOrFail($entry);

        abort_unless(EntryResource::canPrint($entry), 403);

        $services = $entry->services
            ->reject(fn (EntryService $service): bool => $service->isBilledAtPointOfSale())
            ->values();

        return view('receipts.entry', [
            'entry' => $entry,
            'services' => $services,
            'fee' => (int) $entry->admission_fee,
            'total' => (int) $entry->admission_fee + (int) $services->sum('total'),
        ]);
    }
}
