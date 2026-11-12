<?php

namespace App\Http\Resources;

use App\Billing\Support\Branding;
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
        $branding = Branding::of($account);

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
                // Stripe returns file ids here; without a Files API the images are given as their public URLs.
                'branding' => [
                    'icon' => Branding::url($branding->icon),
                    'logo' => Branding::url($branding->logo),
                    'primary_color' => $branding->primaryColor,
                    'secondary_color' => $branding->secondaryColor,
                ],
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
