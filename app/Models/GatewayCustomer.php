<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Which customer at a gateway connection (`reference`: Stripe cus_..., PayPal customer id) is which of ours.
 * Written only from what the gateway confirmed server-to-server; a reference never moves to another customer.
 */
#[Unguarded]
class GatewayCustomer extends Model
{
    use BelongsToAccount;

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function paymentGateway(): BelongsTo
    {
        return $this->belongsTo(PaymentGateway::class);
    }
}
