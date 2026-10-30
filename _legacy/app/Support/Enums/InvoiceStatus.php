<?php

declare(strict_types=1);

namespace App\Support\Enums;

enum InvoiceStatus: string
{
    case Draft = 'draft';
    case Pending = 'pending';
    case Paid = 'paid';
    case Failed = 'failed';
    case Void = 'void';
    case Refunded = 'refunded';
}

