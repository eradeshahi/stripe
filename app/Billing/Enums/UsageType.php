<?php

namespace App\Billing\Enums;

enum UsageType: string
{
    /** Billed in advance for quantity x unit_amount. */
    case Licensed = 'licensed';

    /** Billed in arrears from reported usage records. */
    case Metered = 'metered';
}
