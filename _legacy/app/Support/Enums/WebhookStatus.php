<?php

declare(strict_types=1);

namespace App\Support\Enums;

enum WebhookStatus: string
{
    case Pending = 'pending';
    case Sent = 'sent';
    case Failed = 'failed';
    case Acknowledged = 'acknowledged';
}

