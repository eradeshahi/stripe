<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class SubscriptionUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'plan_id' => ['sometimes', 'uuid'],
            'status' => ['sometimes', 'in:pending,trialing,active,paused,past_due,canceled'],
            'trial_ends_at' => ['nullable', 'date'],
            'billing_cycle_anchor' => ['nullable', 'date'],
            'items' => ['array'],
            'items.*.plan_feature_id' => ['nullable', 'uuid'],
            'items.*.addon_code' => ['nullable', 'string'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1'],
            'items.*.unit_amount_cents' => ['nullable', 'integer', 'min:0'],
            'items.*.usage_type' => ['nullable', 'in:licensed,metered'],
            'metadata' => ['array'],
            'metadata.*' => ['string'],
        ];
    }
}

