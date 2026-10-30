<?php

namespace App\Billing\Enums;

enum ProrationBehavior: string
{
    /** Add proration items to the next regular invoice. */
    case CreateProrations = 'create_prorations';

    /** Create prorations and invoice them right away. */
    case AlwaysInvoice = 'always_invoice';

    case None = 'none';
}
