<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Enums\CollectionMethod;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Services\DunningService;
use App\Billing\Services\InvoicePreviewService;
use App\Billing\Services\InvoiceService;
use App\Billing\Support\Expand;
use App\Billing\Support\InvoiceSearch;
use App\Billing\Support\Page;
use App\Billing\Support\Timestamp;
use App\Http\Controllers\Api\V1\Concerns\ParsesInvoiceInput;
use App\Http\Controllers\Api\V1\Concerns\RejectsUnknownParameters;
use App\Http\Controllers\Controller;
use App\Http\Resources\InvoiceLineItemResource;
use App\Http\Resources\InvoiceResource;
use App\Http\Rules\Metadata;
use App\Http\Rules\TenantExists;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class InvoicesController extends Controller
{
    use ParsesInvoiceInput, RejectsUnknownParameters;

    private const EXPANDABLE = ['customer', 'payments'];

    private const FIELDS = [
        'customer', 'collection_method', 'auto_advance', 'currency', 'days_until_due', 'due_date', 'description', 'footer',
        'statement_descriptor', 'custom_fields', 'default_tax_rates', 'discounts', 'effective_at', 'automatically_finalizes_at',
        'number', 'metadata', 'subscription', 'pending_invoice_items_behavior', 'automatic_tax',
    ];

    private const IGNORED = ['account_tax_ids', 'payment_settings', 'default_payment_method', 'on_behalf_of', 'issuer', 'transfer_data', 'application_fee_amount', 'shipping_cost', 'shipping_details', 'rendering'];

    public function __construct(
        private readonly InvoiceService $invoices,
        private readonly InvoicePreviewService $previews,
    ) {}

    public function index(Request $request): JsonResponse
    {
        Expand::parse($request, self::EXPANDABLE, list: true);

        $status = $request->query('status');
        $method = $request->query('collection_method');

        if ($status !== null && (! is_string($status) || InvoiceStatus::tryFrom($status) === null)) {
            throw BillingException::invalid('Invalid status filter.', 'status');
        }

        if ($method !== null && (! is_string($method) || CollectionMethod::tryFrom($method) === null)) {
            throw BillingException::invalid('Invalid collection_method filter.', 'collection_method');
        }

        $query = Invoice::query()
            ->with(['lines', ...$this->expansions($request)])
            // Drafts show the customer's live contact details; load them in one query, not one per row.
            ->afterQuery(function ($invoices): void {
                $invoices->where('status', InvoiceStatus::Draft)->loadMissing('customer');
            })
            ->when($request->query('customer'), fn ($q, $id) => $q->where('customer_id', $id))
            ->when($request->query('subscription'), fn ($q, $id) => $q->where('subscription_id', $id))
            ->when($status, fn ($q, $value) => $q->where('status', $value))
            ->when($method, fn ($q, $value) => $q->where('collection_method', $value));

        $this->filterDueDate($query, $request->query('due_date'));

        return response()->json(Page::of($query, $request, InvoiceResource::class));
    }

    public function show(Request $request, string $invoice): JsonResponse
    {
        Expand::parse($request, self::EXPANDABLE);

        return $this->respond($this->find($invoice, with: $this->expansions($request)));
    }

    public function store(Request $request): JsonResponse
    {
        $this->rejectUnknown($request, self::FIELDS, self::IGNORED);
        $this->castBooleans($request, ['auto_advance', 'automatic_tax.enabled']);

        $data = $request->validate(['customer' => ['required', 'string', new TenantExists(Customer::class)]] + $this->rules() + [
            'subscription' => ['nullable', 'string', new TenantExists(Subscription::class)],
            'pending_invoice_items_behavior' => ['nullable', Rule::in(['include', 'exclude'])],
            'number' => ['nullable', 'string', 'max:26'],
        ]);

        $data = $this->prepare($request, $data);

        return $this->respond($this->invoices->createDraft(Customer::query()->findOrFail($data['customer']), $data));
    }

    public function update(Request $request, string $invoice): JsonResponse
    {
        $this->rejectUnknown($request, array_diff(self::FIELDS, ['customer', 'currency', 'subscription', 'pending_invoice_items_behavior']), self::IGNORED);
        $this->castBooleans($request, ['auto_advance', 'automatic_tax.enabled']);

        $data = $request->validate($this->rules() + ['number' => ['nullable', 'string', 'max:26']]);
        $data = $this->prepare($request, $data);

        return $this->respond($this->invoices->update($this->find($invoice), $data));
    }

    public function destroy(string $invoice): JsonResponse
    {
        $deleted = $this->invoices->delete($this->find($invoice));

        return response()->json(['id' => $deleted->id, 'object' => 'invoice', 'deleted' => true]);
    }

    public function finalize(Request $request, string $invoice): JsonResponse
    {
        $this->rejectUnknown($request, ['auto_advance']);
        $this->castBooleans($request, ['auto_advance']);
        $data = $request->validate(['auto_advance' => ['nullable', 'boolean']]);

        $finalized = $this->invoices->finalize($this->find($invoice), $data['auto_advance'] ?? null);
        $this->invoices->requestPayment($finalized);

        return $this->respond($finalized->refresh());
    }

    /** The merchant reports a payment it collected (or that arrived out of band). */
    public function pay(Request $request, string $invoice): JsonResponse
    {
        $this->rejectUnknown($request, ['payment_reference', 'amount', 'paid_at', 'paid_out_of_band']);
        $this->castBooleans($request, ['paid_out_of_band']);

        $data = $request->validate([
            'payment_reference' => ['nullable', 'string', 'max:255'],
            'amount' => ['nullable', 'integer', 'min:1', 'max:999999999999'],
            'paid_at' => ['nullable', 'integer'],
            'paid_out_of_band' => ['nullable', 'boolean'],
        ]);

        return $this->respond($this->invoices->recordPayment($this->find($invoice), [
            'reference' => $data['payment_reference'] ?? null,
            'amount' => $data['amount'] ?? null,
            'out_of_band' => (bool) ($data['paid_out_of_band'] ?? false),
            'paid_at' => isset($data['paid_at']) ? CarbonImmutable::createFromTimestampUTC($data['paid_at']) : null,
        ]));
    }

    public function paymentFailed(Request $request, string $invoice): JsonResponse
    {
        $this->rejectUnknown($request, ['failure_code', 'failure_message']);
        $data = $request->validate(['failure_code' => ['nullable', 'string', 'max:100'], 'failure_message' => ['nullable', 'string', 'max:500']]);

        return $this->respond($this->invoices->paymentFailed($this->find($invoice), $data['failure_code'] ?? null, $data['failure_message'] ?? null));
    }

    public function requestPayment(string $invoice): JsonResponse
    {
        return $this->respond(app(DunningService::class)->requestNow($this->find($invoice)));
    }

    public function send(string $invoice): JsonResponse
    {
        return $this->respond($this->invoices->send($this->find($invoice)));
    }

    public function void(string $invoice): JsonResponse
    {
        return $this->respond($this->invoices->void($this->find($invoice)));
    }

    public function markUncollectible(string $invoice): JsonResponse
    {
        return $this->respond($this->invoices->markUncollectible($this->find($invoice)));
    }

    public function lines(Request $request, string $invoice): JsonResponse
    {
        $invoice = $this->find($invoice);
        $query = $invoice->lines()->getQuery()->with('invoice');

        return response()->json(Page::of($query, $request, InvoiceLineItemResource::class, "/v1/invoices/{$invoice->id}/lines"));
    }

    public function upcoming(Request $request): JsonResponse
    {
        return $this->preview($request, $request->query());
    }

    public function createPreview(Request $request): JsonResponse
    {
        return $this->preview($request, $request->all());
    }

    /** @param  array<string, mixed>  $input */
    private function preview(Request $request, array $input): JsonResponse
    {
        unset($input['expand']);

        if (in_array($input['automatic_tax']['enabled'] ?? null, ['true', 'false'], true)) {
            $input['automatic_tax']['enabled'] = $input['automatic_tax']['enabled'] === 'true';
        }

        $validator = validator($input, [
            'customer' => ['nullable', 'string'],
            'subscription' => ['nullable', 'string'],
            'currency' => ['nullable', 'string', 'alpha', 'size:3'],
            'invoice_items' => ['nullable', 'array', 'max:250'],
            'invoice_items.*.amount' => ['nullable', 'integer', 'between:-999999999999,999999999999'],
            'invoice_items.*.unit_amount' => ['nullable', 'integer', 'between:-999999999999,999999999999'],
            'invoice_items.*.quantity' => ['nullable', 'integer', 'min:0', 'max:999999'],
            'invoice_items.*.price' => ['nullable', 'string'],
            'invoice_items.*.description' => ['nullable', 'string', 'max:5000'],
            'invoice_items.*.tax_rates' => ['nullable', 'array', 'max:10'],
            'invoice_items.*.tax_rates.*' => ['string'],
            'invoice_items.*.period.start' => ['nullable', 'integer'],
            'invoice_items.*.period.end' => ['nullable', 'integer'],
            'subscription_details' => ['nullable', 'array'],
            'subscription_details.items' => ['nullable', 'array', 'max:20'],
            'subscription_details.items.*.price' => ['required', 'string'],
            'subscription_details.items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:999999999'],
            'automatic_tax' => ['nullable', 'array'],
            'automatic_tax.enabled' => ['required_with:automatic_tax', 'boolean'],
        ]);

        $data = $validator->validate();

        foreach ($data['invoice_items'] ?? [] as $i => $item) {
            foreach (['start', 'end'] as $edge) {
                if (isset($item['period'][$edge])) {
                    $data['invoice_items'][$i]['period'][$edge] = CarbonImmutable::createFromTimestampUTC((int) $item['period'][$edge]);
                }
            }
        }

        $specs = $this->discountSpecs($request->duplicate($input, $input), 'discounts');

        if ($specs !== null) {
            $data['discounts'] = $specs;
        }

        return $this->respond($this->previews->preview($data));
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'collection_method' => ['nullable', Rule::in(['charge_automatically', 'send_invoice'])],
            'auto_advance' => ['nullable', 'boolean'],
            'currency' => ['nullable', 'string', 'alpha', 'size:3'],
            'days_until_due' => ['nullable', 'integer', 'between:1,3650'],
            'due_date' => ['nullable', 'integer'],
            'description' => ['nullable', 'string', 'max:1500'],
            'footer' => ['nullable', 'string', 'max:5000'],
            'statement_descriptor' => ['nullable', 'string', 'max:22'],
            'custom_fields' => ['nullable', 'array', 'max:4'],
            'custom_fields.*.name' => ['required', 'string', 'max:40'],
            'custom_fields.*.value' => ['required', 'string', 'max:140'],
            'default_tax_rates' => ['nullable', 'array', 'max:10'],
            'default_tax_rates.*' => ['string'],
            'effective_at' => ['nullable', 'integer'],
            'automatically_finalizes_at' => ['nullable', 'integer'],
            'metadata' => ['nullable', new Metadata],
            'automatic_tax' => ['nullable', 'array'],
            'automatic_tax.enabled' => ['required_with:automatic_tax', 'boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function prepare(Request $request, array $data): array
    {
        $data = $this->timestamps($data, ['effective_at', 'automatically_finalizes_at', 'due_date']);

        if (isset($data['automatically_finalizes_at']) && $data['automatically_finalizes_at']->isAfter(now()->addYears(5))) {
            throw BillingException::invalid('automatically_finalizes_at must be within 5 years.', 'automatically_finalizes_at');
        }

        if (isset($data['metadata']) && $request->isMethod('POST') && ! $request->route('invoice')) {
            $data['metadata'] = Metadata::normalize($data['metadata']);
        }

        $specs = $this->discountSpecs($request);

        if ($specs !== null) {
            $data['discounts'] = $specs;
        }

        // Explicit nulls mean "not given" on create; update treats absent keys as untouched.
        return array_filter($data, fn ($value, $key) => $value !== null || in_array($key, ['description', 'footer', 'statement_descriptor', 'custom_fields', 'metadata'], true), ARRAY_FILTER_USE_BOTH);
    }

    /** @param  list<string>  $with */
    private function find(string $id, array $with = []): Invoice
    {
        return Invoice::query()->with($with)->find($id) ?? throw BillingException::missing("No such invoice: ':id'", replace: ['id' => $id]);
    }

    /** @return list<string> */
    public function search(Request $request): JsonResponse
    {
        Expand::parse($request, self::EXPANDABLE, list: true);

        $query = Invoice::query()->with(['lines', ...$this->expansions($request)])
            ->afterQuery(function ($invoices): void {
                $invoices->where('status', InvoiceStatus::Draft)->loadMissing('customer');
            });

        return response()->json(InvoiceSearch::result($query, $request, InvoiceResource::class));
    }

    private function expansions(Request $request): array
    {
        return array_filter([
            Expand::has($request, 'customer') ? 'customer' : null,
            Expand::has($request, 'payments') ? 'invoicePayments' : null,
        ]);
    }

    private function respond(Invoice $invoice): JsonResponse
    {
        return InvoiceResource::make($invoice)->response()->setStatusCode(200);
    }

    private function filterDueDate(mixed $query, mixed $filter): void
    {
        if ($filter === null) {
            return;
        }

        $operators = ['gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<='];

        foreach (is_array($filter) ? $filter : ['gte' => $filter] as $op => $timestamp) {
            if (! isset($operators[$op]) || ! Timestamp::isValid($timestamp)) {
                throw BillingException::invalid('Invalid due_date filter.', 'due_date');
            }

            $query->where('due_date', $operators[$op], CarbonImmutable::createFromTimestampUTC((int) $timestamp));
        }
    }
}
