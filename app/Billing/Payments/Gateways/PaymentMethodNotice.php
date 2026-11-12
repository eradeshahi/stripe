<?php

namespace App\Billing\Payments\Gateways;

/** A saved method the gateway reported (re-fetched server-to-server); nothing in it comes from the browser. */
final readonly class PaymentMethodNotice
{
    public const ATTACHED = 'attached';

    public const DETACHED = 'detached';

    /** The gateway customer is gone: its mapping is dropped ($token is the customer reference). */
    public const CUSTOMER_DELETED = 'customer_deleted';

    /**
     * @param  array<string, mixed>|null  $details  type card|external, card{brand,last4,exp_month,exp_year}, billing_details
     */
    public function __construct(
        public string $action,
        public string $token,
        public ?string $customerReference = null,
        public ?string $customerHint = null,
        public ?array $details = null,
        public string $origin = 'gateway',
        // Our mode=setup checkout session (cs_...) and the gateway's session that completed it.
        public ?string $setupSession = null,
        public ?string $sessionReference = null,
    ) {}
}
