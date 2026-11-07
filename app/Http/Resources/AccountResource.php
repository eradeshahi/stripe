<?php

namespace App\Http\Resources;

use App\Models\Account;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** The merchant account as the API and account.updated events show it: no keys, secrets, MFA or operator notes. */
class AccountResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var Account $account */
        $account = $this->resource;

        return [
            'id' => $account->getKey(),
            'object' => 'account',
            'name' => $account->name,
            'email' => $account->email,
            'country' => $account->country,
            'default_currency' => strtolower($account->settings['default_currency'] ?? config('billing.default_currency', 'usd')),
            'settings' => [
                'locale' => $account->locale,
                'timezone' => $account->timezone,
                'persian_digits' => (bool) $account->persian_digits,
                'irr_display' => $account->irr_display,
            ],
            'live_mode' => [
                'enabled' => (bool) $account->live_enabled,
                'requested_at' => $account->live_requested_at?->getTimestamp(),
                'approved_at' => $account->live_approved_at?->getTimestamp(),
            ],
            'suspended' => $account->isSuspended(),
            'suspended_at' => $account->suspended_at?->getTimestamp(),
            'created' => $account->created_at?->getTimestamp(),
        ];
    }
}
