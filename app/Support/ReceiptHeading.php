<?php

declare(strict_types=1);

namespace App\Support;

/** The free sentence printed at the top of receipts, remembered per device. */
final class ReceiptHeading
{
    /** Browser storage key, shared by the print pages and the point of sale. */
    public const STORAGE_KEY = 'sz-receipt-heading';
}
