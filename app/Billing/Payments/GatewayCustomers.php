<?php

namespace App\Billing\Payments;

use App\Models\GatewayCustomer;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** The customer mapping of a connection, inside the current account and mode. */
class GatewayCustomers
{
    /** Our customer id for a gateway customer of this connection, or null when it is not known. */
    public function customerId(string $gatewayId, string $reference): ?string
    {
        return GatewayCustomer::query()->where('payment_gateway_id', $gatewayId)->where('reference', $reference)->value('customer_id');
    }

    /** The gateway customer this connection uses for our customer (the latest one recorded). */
    public function reference(string $gatewayId, string $customerId): ?string
    {
        return GatewayCustomer::query()->where('payment_gateway_id', $gatewayId)->where('customer_id', $customerId)->orderByDesc('id')->value('reference');
    }

    /** First mapping wins: a reference already known for another customer is left alone (false). */
    public function remember(string $gatewayId, string $customerId, string $reference): bool
    {
        $known = $this->customerId($gatewayId, $reference);

        if ($known !== null) {
            return $known === $customerId;
        }

        try {
            DB::transaction(fn () => GatewayCustomer::create(['payment_gateway_id' => $gatewayId, 'customer_id' => $customerId, 'reference' => $reference]));
        } catch (UniqueConstraintViolationException) {
            return $this->customerId($gatewayId, $reference) === $customerId;
        }

        return true;
    }

    public function forget(string $gatewayId, string $reference): void
    {
        GatewayCustomer::query()->where('payment_gateway_id', $gatewayId)->where('reference', $reference)->delete();
    }
}
