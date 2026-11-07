<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\InvoiceItemService;
use App\Http\Controllers\Api\V1\Concerns\RejectsUnknownParameters;
use App\Http\Controllers\Controller;
use App\Http\Resources\InvoiceLineItemResource;
use App\Http\Resources\InvoiceResource;
use App\Http\Rules\Metadata;
use App\Models\Invoice;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Line editing on draft invoices; every mutation is rejected with `invoice_not_editable` once the invoice is finalized. */
class InvoiceLinesController extends Controller
{
    use RejectsUnknownParameters;

    private const EDIT_FIELDS = ['description', 'metadata', 'period', 'quantity', 'amount', 'discountable', 'tax_rates', 'discounts'];

    private const ADD_FIELDS = [...self::EDIT_FIELDS, 'price', 'unit_amount', 'invoice_item'];

    public function __construct(private readonly InvoiceItemService $items) {}

    public function update(Request $request, string $invoice, string $line): JsonResponse
    {
        $this->rejectUnknown($request, self::EDIT_FIELDS);

        $data = $this->clean($request->all(), self::EDIT_FIELDS, 'line');

        return InvoiceLineItemResource::make($this->items->updateLine($this->find($invoice), $line, $data))->response()->setStatusCode(200);
    }

    public function addLines(Request $request, string $invoice): JsonResponse
    {
        $this->rejectUnknown($request, ['lines']);

        $lines = array_map(fn (array $line) => $this->clean($line, self::ADD_FIELDS, 'lines'), $this->batch($request));

        return $this->respond($this->items->editLines($this->find($invoice), add: $lines));
    }

    public function updateLines(Request $request, string $invoice): JsonResponse
    {
        $this->rejectUnknown($request, ['lines']);

        $update = [];

        foreach ($this->batch($request) as $line) {
            $id = $line['id'] ?? throw BillingException::invalid('Each line needs an id.', 'lines');
            unset($line['id']);
            $update[$id] = $this->clean($line, self::EDIT_FIELDS, 'lines');
        }

        return $this->respond($this->items->editLines($this->find($invoice), update: $update));
    }

    public function removeLines(Request $request, string $invoice): JsonResponse
    {
        $this->rejectUnknown($request, ['lines']);

        $remove = [];

        foreach ($this->batch($request) as $line) {
            $id = $line['id'] ?? throw BillingException::invalid('Each line needs an id.', 'lines');
            $behavior = $line['behavior'] ?? 'delete';

            if (! in_array($behavior, ['delete', 'unassign'], true)) {
                throw BillingException::invalid('behavior must be delete or unassign.', 'lines');
            }

            $remove[$id] = $behavior;
        }

        return $this->respond($this->items->editLines($this->find($invoice), remove: $remove));
    }

    /** @return list<array<string, mixed>> */
    private function batch(Request $request): array
    {
        $lines = $request->input('lines');

        if (! is_array($lines) || $lines === [] || ! array_is_list($lines) || count($lines) > 250) {
            throw BillingException::invalid('lines must be a list of 1 to 250 entries.', 'lines');
        }

        foreach ($lines as $line) {
            if (! is_array($line)) {
                throw BillingException::invalid('Each entry in lines must be an object.', 'lines');
            }
        }

        return $lines;
    }

    /**
     * Validate one line payload; only keys the client sent survive, so absent means untouched.
     *
     * @param  array<string, mixed>  $input
     * @param  list<string>  $allowed
     * @return array<string, mixed>
     */
    private function clean(array $input, array $allowed, string $param): array
    {
        $unknown = array_diff(array_keys($input), [...$allowed, 'id', 'behavior', 'expand']);

        if ($unknown !== []) {
            throw new BillingException('Received unknown parameter: :param', param: $param, errorCode: 'parameter_unknown', replace: ['param' => reset($unknown)]);
        }

        if (in_array($input['discountable'] ?? null, ['true', 'false'], true)) {
            $input['discountable'] = $input['discountable'] === 'true';
        }

        $validator = Validator::make($input, [
            'description' => ['nullable', 'string', 'max:5000'],
            'metadata' => ['nullable', new Metadata],
            'period' => ['nullable', 'array'],
            'period.start' => ['required_with:period', 'integer'],
            'period.end' => ['required_with:period', 'integer', 'gte:period.start'],
            'quantity' => ['nullable', 'integer', 'min:0', 'max:999999'],
            'amount' => ['nullable', 'integer', 'between:-999999999999,999999999999'],
            'unit_amount' => ['nullable', 'integer', 'between:-999999999999,999999999999'],
            'price' => ['nullable', 'string'],
            'invoice_item' => ['nullable', 'string'],
            'discountable' => ['nullable', 'boolean'],
            'tax_rates' => ['nullable', 'array', 'max:10'],
            'tax_rates.*' => ['string'],
            'discounts' => ['nullable', 'array', 'max:20'],
            'discounts.*' => ['array'],
            'discounts.*.coupon' => ['nullable', 'string', 'max:255'],
            'discounts.*.promotion_code' => ['nullable', 'string', 'max:255'],
            'id' => ['nullable', 'string'],
            'behavior' => ['nullable', Rule::in(['delete', 'unassign'])],
        ]);

        if ($validator->fails()) {
            throw BillingException::invalid($validator->errors()->first(), $param);
        }

        $data = array_intersect_key($validator->validated(), array_flip($allowed));

        foreach (['start', 'end'] as $edge) {
            if (isset($data['period'][$edge])) {
                $data['period'][$edge] = CarbonImmutable::createFromTimestampUTC((int) $data['period'][$edge]);
            }
        }

        if (array_key_exists('discounts', $data)) {
            $data['discounts'] = array_values(array_map(fn (array $spec) => array_filter($spec, fn ($v) => $v !== null && $v !== ''), $data['discounts'] ?? []));
        }

        return $data;
    }

    private function find(string $id): Invoice
    {
        return Invoice::query()->find($id) ?? throw BillingException::missing("No such invoice: ':id'", replace: ['id' => $id]);
    }

    private function respond(Invoice $invoice): JsonResponse
    {
        return InvoiceResource::make($invoice)->response()->setStatusCode(200);
    }
}
