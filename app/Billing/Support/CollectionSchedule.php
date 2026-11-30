<?php

namespace App\Billing\Support;

use App\Models\BillingSettings;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;

/** Validation shared by the account's billing settings and dunning policies, which hold the same schedule. */
final class CollectionSchedule
{
    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'renewal_grace_hours' => ['required', 'integer', 'between:0,168'],
            'payment_request_interval_hours' => ['required', 'integer', 'between:1,48'],
            'dunning_retry_days' => ['present', 'array', 'max:8'],
            'dunning_retry_days.*' => ['integer', 'between:1,60'],
            'dunning_max_days' => ['required', 'integer', 'between:1,90'],
            'final_action' => ['required', Rule::in(BillingSettings::FINAL_ACTIONS)],
            'mark_uncollectible' => ['required', 'boolean'],
            'access_cutoff_days' => ['nullable', 'integer', 'between:0,90'],
        ];
    }

    /** @param  array<string, mixed>  $merged */
    public static function check(Validator $validator, array $merged): void
    {
        $days = array_map('intval', is_array($merged['dunning_retry_days'] ?? null) ? $merged['dunning_retry_days'] : []);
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

        if (($merged['access_cutoff_days'] ?? null) !== null && (int) $merged['access_cutoff_days'] >= (int) $merged['dunning_max_days']) {
            $validator->errors()->add('access_cutoff_days', 'The access_cutoff_days must be below dunning_max_days; the final action ends access at that point anyway.');
        }
    }

    /**
     * @param  array<string, mixed>  $data  validated
     * @return array<string, mixed>
     */
    public static function normalize(array $data): array
    {
        $data['dunning_retry_days'] = array_map('intval', $data['dunning_retry_days']);
        $data['mark_uncollectible'] = filter_var($data['mark_uncollectible'], FILTER_VALIDATE_BOOLEAN);
        $data['access_cutoff_days'] = ($data['access_cutoff_days'] ?? null) === null ? null : (int) $data['access_cutoff_days'];

        return $data;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function prepare(array $input): array
    {
        if (isset($input['mark_uncollectible']) && in_array($input['mark_uncollectible'], ['true', 'false'], true)) {
            $input['mark_uncollectible'] = $input['mark_uncollectible'] === 'true';
        }

        if (array_key_exists('dunning_retry_days', $input) && in_array($input['dunning_retry_days'], ['', null], true)) {
            $input['dunning_retry_days'] = [];
        }

        if (($input['access_cutoff_days'] ?? null) === '') {
            $input['access_cutoff_days'] = null;
        }

        return $input;
    }
}
