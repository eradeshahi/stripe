<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use Illuminate\Http\Request;

trait ParsesSubscriptionInput
{
    /**
     * Form-encoded input as the API sees it: empty strings become null (so `cancel_at=` clears) and
     * "true"/"false" become booleans. Metadata values stay strings.
     *
     * @return array<string, mixed>
     */
    protected function input(Request $request): array
    {
        return $this->normalizeInput($request->except(['expand']));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeInput(array $data): array
    {
        $booleans = ['cancel_at_period_end', 'deleted', 'clear_usage', 'invoice_now', 'prorate', 'off_session', 'reset_billing_cycle_anchor', 'enabled'];

        foreach ($data as $key => $value) {
            if ($key === 'metadata') {
                $data[$key] = $value === '' ? null : $value;
            } elseif (is_array($value)) {
                $data[$key] = $this->normalizeInput($value);
            } elseif ($value === '') {
                $data[$key] = null;
            } elseif (is_string($key) && in_array($key, $booleans, true) && in_array($value, ['true', 'false'], true)) {
                $data[$key] = $value === 'true';
            }
        }

        return $data;
    }
}
