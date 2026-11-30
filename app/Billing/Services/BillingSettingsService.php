<?php

namespace App\Billing\Services;

use App\Billing\Support\CollectionSchedule;
use App\Models\BillingSettings;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class BillingSettingsService
{
    public const KEYS = [
        'renewal_grace_hours', 'payment_request_interval_hours', 'dunning_retry_days', 'dunning_max_days',
        'final_action', 'mark_uncollectible', 'access_cutoff_days', 'incomplete_expiry_hours', 'invoice_prefix', 'customer_emails',
        'renewal_reminder_days', 'late_usage',
    ];

    /** @param  array<string, mixed>  $input */
    public function update(array $input): BillingSettings
    {
        $current = BillingSettings::current();
        $input = $this->normalize($input);
        $base = ['customer_emails' => $current->customerEmails(), 'late_usage' => $current->lateUsage()] + $current->only(self::KEYS);

        if (is_array($input['customer_emails'] ?? null)) {
            $input['customer_emails'] = array_merge($base['customer_emails'], $input['customer_emails']);
        }

        $merged = array_merge($base, array_intersect_key($input, array_flip(self::KEYS)));

        $data = Validator::make($merged, CollectionSchedule::rules() + [
            'incomplete_expiry_hours' => ['required', 'integer', 'between:1,72'],
            'invoice_prefix' => ['nullable', 'string', 'max:12', 'regex:/^[A-Za-z0-9-]+$/'],
            'customer_emails' => ['required', 'array'],
            'renewal_reminder_days' => ['required', 'integer', Rule::in(BillingSettings::RENEWAL_REMINDER_DAYS)],
            'late_usage' => ['required', Rule::in([BillingSettings::LATE_USAGE_INVOICE, BillingSettings::LATE_USAGE_RECORD])],
        ])->after(function ($validator) use ($merged): void {
            foreach (is_array($merged['customer_emails']) ? $merged['customer_emails'] : [] as $type => $value) {
                if (! array_key_exists($type, BillingSettings::EMAIL_DEFAULTS)) {
                    $validator->errors()->add('customer_emails', "Unknown customer email type: {$type}.");
                } elseif ($value !== null && filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === null) {
                    $validator->errors()->add('customer_emails', "The customer_emails.{$type} must be true or false.");
                }
            }

            if ($validator->errors()->isEmpty()) {
                CollectionSchedule::check($validator, $merged);
            }
        })->validate();

        $data = CollectionSchedule::normalize($data);
        $data['renewal_reminder_days'] = (int) $data['renewal_reminder_days'];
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
        $input = CollectionSchedule::prepare($input);

        if (is_array($input['customer_emails'] ?? null)) {
            $input['customer_emails'] = array_map(
                fn ($value) => is_string($value) && in_array($value, ['true', 'false', ''], true) ? ['true' => true, 'false' => false, '' => null][$value] : $value,
                $input['customer_emails'],
            );
        }

        return $input;
    }
}
