<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Billing\Exceptions\BillingException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

trait ParsesInvoiceInput
{
    /**
     * Form-style "true"/"false" strings become booleans for the named fields.
     *
     * @param  list<string>  $fields
     */
    protected function castBooleans(Request $request, array $fields): void
    {
        foreach ($fields as $field) {
            if (in_array($request->input($field), ['true', 'false'], true)) {
                $input = $request->all();
                data_set($input, $field, $request->input($field) === 'true');
                $request->merge($input);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    protected function timestamps(array $data, array $fields): array
    {
        foreach ($fields as $field) {
            if (isset($data[$field])) {
                $data[$field] = CarbonImmutable::createFromTimestampUTC((int) $data[$field]);
            }
        }

        return $data;
    }

    /**
     * `discounts`: absent = inherit (null), "" or [] = none, otherwise a list of {coupon|promotion_code|discount}.
     *
     * @return list<array<string, string>>|null
     */
    protected function discountSpecs(Request $request, string $field = 'discounts'): ?array
    {
        if (! $request->has($field)) {
            return null;
        }

        $value = $request->input($field);

        if ($value === '' || $value === null) {
            return [];
        }

        $validator = Validator::make([$field => $value], [
            $field => ['array', 'max:20'],
            "{$field}.*" => ['array'],
            "{$field}.*.coupon" => ['nullable', 'string', 'max:255'],
            "{$field}.*.promotion_code" => ['nullable', 'string', 'max:255'],
            "{$field}.*.discount" => ['nullable', 'string', 'max:255'],
        ]);

        if ($validator->fails()) {
            throw BillingException::invalid($validator->errors()->first(), $field);
        }

        return array_values(array_map(fn (array $spec) => array_filter($spec, fn ($v) => $v !== null && $v !== ''), $value));
    }
}
