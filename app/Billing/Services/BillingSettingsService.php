<?php

namespace App\Billing\Services;

use App\Models\BillingSettings;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class BillingSettingsService
{
    public const KEYS = [
        'renewal_grace_hours', 'payment_request_interval_hours', 'dunning_retry_days', 'dunning_max_days',
        'final_action', 'mark_uncollectible', 'incomplete_expiry_hours', 'invoice_prefix', 'customer_emails',
        'renewal_reminder_days',
    ];

    /** @param  array<string, mixed>  $input */
    public function update(array $input): BillingSettings
    {
        $current = BillingSettings::current();
        $input = $this->normalize($input);
        $base = ['customer_emails' => $current->customerEmails()] + $current->only(self::KEYS);

        if (is_array($input['customer_emails'] ?? null)) {
            $input['customer_emails'] = array_merge($base['customer_emails'], $input['customer_emails']);
        }

        $merged = array_merge($base, array_intersect_key($input, array_flip(self::KEYS)));

        $data = Validator::make($merged, [
            'renewal_grace_hours' => ['required', 'integer', 'between:0,168'],
            'payment_request_interval_hours' => ['required', 'integer', 'between:1,48'],
            'dunning_retry_days' => ['present', 'array', 'max:8'],
            'dunning_retry_days.*' => ['integer', 'between:1,60'],
            'dunning_max_days' => ['required', 'integer', 'between:1,90'],
            'final_action' => ['required', Rule::in(BillingSettings::FINAL_ACTIONS)],
            'mark_uncollectible' => ['required', 'boolean'],
            'incomplete_expiry_hours' => ['required', 'integer', 'between:1,72'],
            'invoice_prefix' => ['nullable', 'string', 'max:12', 'regex:/^[A-Za-z0-9-]+$/'],
            'customer_emails' => ['required', 'array'],
            'renewal_reminder_days' => ['required', 'integer', Rule::in(BillingSettings::RENEWAL_REMINDER_DAYS)],
        ])->after(function ($validator) use ($merged): void {
            foreach (is_array($merged['customer_emails']) ? $merged['customer_emails'] : [] as $type => $value) {
                if (! array_key_exists($type, BillingSettings::EMAIL_DEFAULTS)) {
                    $validator->errors()->add('customer_emails', "Unknown customer email type: {$type}.");
                } elseif ($value !== null && filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === null) {
                    $validator->errors()->add('customer_emails', "The customer_emails.{$type} must be true or false.");
                }
            }

            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $days = array_map('intval', $merged['dunning_retry_days']);
            $sorted = array_values(array_unique($days));
            sort($sorted);

            if ($days !== $sorted) {
                $validator->errors()->add('dunning_retry_days', 'The dunning_retry_days must be strictly ascending.');
            } elseif ($days !== [] && (int) $merged['dunning_max_days'] < end($days)) {
                $validator->errors()->add('dunning_max_days', 'The dunning_max_days must not be below the last retry day.');
            }

            if ((int) $merged['payment_request_interval_hours'] > max((int) $merged['renewal_grace_hours'], 1)) {
                $validator->errors()->add('payment_request_interval_hours', 'The payment_request_interval_hours must not exceed the grace window.');
            }
        })->validate();

        $data['dunning_retry_days'] = array_map('intval', $data['dunning_retry_days']);
        $data['renewal_reminder_days'] = (int) $data['renewal_reminder_days'];
        $data['mark_uncollectible'] = filter_var($data['mark_uncollectible'], FILTER_VALIDATE_BOOLEAN);
        $data['customer_emails'] = array_map(fn ($value) => $value === null ? null : filter_var($value, FILTER_VALIDATE_BOOLEAN), $data['customer_emails']);
        $data['invoice_prefix'] = ($data['invoice_prefix'] ?? '') === '' ? null : $data['invoice_prefix'];

        if ($current->exists) {
            $current->update($data);

            return $current;
        }

        return BillingSettings::create($data);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function normalize(array $input): array
    {
        if (isset($input['mark_uncollectible']) && in_array($input['mark_uncollectible'], ['true', 'false'], true)) {
            $input['mark_uncollectible'] = $input['mark_uncollectible'] === 'true';
        }

        if (is_array($input['customer_emails'] ?? null)) {
            $input['customer_emails'] = array_map(
                fn ($value) => is_string($value) && in_array($value, ['true', 'false', ''], true) ? ['true' => true, 'false' => false, '' => null][$value] : $value,
                $input['customer_emails'],
            );
        }

        if (array_key_exists('dunning_retry_days', $input) && in_array($input['dunning_retry_days'], ['', null], true)) {
            $input['dunning_retry_days'] = [];
        }

        return $input;
    }
}
