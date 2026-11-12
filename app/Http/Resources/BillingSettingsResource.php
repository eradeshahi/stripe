<?php

namespace App\Http\Resources;

use App\Models\BillingSettings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin BillingSettings */
class BillingSettingsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'object' => 'billing_settings',
            'livemode' => (bool) $this->livemode,
            'renewal_grace_hours' => $this->renewal_grace_hours,
            'payment_request_interval_hours' => $this->payment_request_interval_hours,
            'dunning_retry_days' => $this->dunning_retry_days,
            'dunning_max_days' => $this->dunning_max_days,
            'final_action' => $this->final_action,
            'mark_uncollectible' => $this->mark_uncollectible,
            'incomplete_expiry_hours' => $this->incomplete_expiry_hours,
            'invoice_prefix' => $this->invoice_prefix,
            'customer_emails' => $this->customerEmails(),
            'renewal_reminder_days' => $this->renewal_reminder_days,
        ];
    }
}
