<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\UserPermission;
use App\Models\Invoice;
use App\Support\FinanceAccess;
use Illuminate\Contracts\View\View;

class InvoicePrintController extends Controller
{
    public function __invoke(Invoice $invoice): View
    {
        abort_unless(FinanceAccess::permits(UserPermission::PrintInvoice, $invoice), 403);

        $invoice->load(['items.inventoryItem', 'items.service', 'center', 'user']);

        return view('pos.invoice-print', ['invoice' => $invoice]);
    }
}
