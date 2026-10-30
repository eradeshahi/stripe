<?php

namespace App\Billing\Enums;

enum CollectionMethod: string
{
    /** The engine collects payment itself through the default provider (needs off-session charging). */
    case ChargeAutomatically = 'charge_automatically';

    /** The invoice is opened and the customer pays it, e.g. via a redirect to an external gateway. */
    case SendInvoice = 'send_invoice';
}
