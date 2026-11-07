<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\InvoiceItemService;
use App\Billing\Support\Expand;
use App\Billing\Support\Page;
use App\Http\Controllers\Api\V1\Concerns\ParsesInvoiceInput;
use App\Http\Controllers\Api\V1\Concerns\RejectsUnknownParameters;
use App\Http\Controllers\Controller;
use App\Http\Resources\InvoiceItemResource;
use App\Http\Rules\Metadata;
use App\Http\Rules\TenantExists;
use App\Models\Customer;
use App\Models\InvoiceItem;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InvoiceItemsController extends Controller
{
    use ParsesInvoiceInput, RejectsUnknownParameters;

    private const EXPANDABLE = ['customer', 'invoice'];

    private const FIELDS = [
        'amount', 'price', 'unit_amount', 'quantity', 'currency', 'description', 'discountable', 'discounts', 'invoice',
        'subscription', 'tax_rates', 'period', 'metadata',
    ];

    public function __construct(private readonly InvoiceItemService $items) {}

    public function index(Request $request): JsonResponse
    {
        Expand::parse($request, self::EXPANDABLE, list: true);

        $pending = $request->query('pending');

        $query = InvoiceItem::query()
            ->with(Expand::relations($request))
            ->when($request->query('customer'), fn ($q, $id) => $q->where('customer_id', $id))
            ->when($request->query('invoice'), fn ($q, $id) => $q->where('invoice_id', $id))
            ->when($pending !== null, fn ($q) => filter_var($pending, FILTER_VALIDATE_BOOLEAN) ? $q->whereNull('invoice_id') : $q->whereNotNull('invoice_id'));

        return response()->json(Page::of($query, $request, InvoiceItemResource::class));
    }

    public function show(Request $request, string $item): JsonResponse
    {
        Expand::parse($request, self::EXPANDABLE);

        return $this->respond($this->find($item)->load(Expand::relations($request)));
    }

    public function store(Request $request): JsonResponse
    {
        $this->rejectUnknown($request, ['customer', ...self::FIELDS]);
        $this->castBooleans($request, ['discountable']);

        $data = $request->validate(['customer' => ['required', 'string', new TenantExists(Customer::class)]] + $this->rules());
        $data = $this->prepare($request, $data);

        return $this->respond($this->items->create(Customer::query()->findOrFail($data['customer']), $data));
    }

    public function update(Request $request, string $item): JsonResponse
    {
        $this->rejectUnknown($request, array_diff(self::FIELDS, ['price', 'currency', 'invoice', 'subscription', 'discounts']));
        $this->castBooleans($request, ['discountable']);

        $data = $this->prepare($request, $request->validate($this->rules()));

        return $this->respond($this->items->update($this->find($item), $data));
    }

    public function destroy(string $item): JsonResponse
    {
        $deleted = $this->items->delete($this->find($item));

        return response()->json(['id' => $deleted->id, 'object' => 'invoiceitem', 'deleted' => true]);
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'amount' => ['nullable', 'integer', 'between:-999999999999,999999999999'],
            'price' => ['nullable', 'string'],
            'unit_amount' => ['nullable', 'integer', 'between:-999999999999,999999999999'],
            'quantity' => ['nullable', 'integer', 'min:0', 'max:999999'],
            'currency' => ['nullable', 'string', 'alpha', 'size:3'],
            'description' => ['nullable', 'string', 'max:5000'],
            'discountable' => ['nullable', 'boolean'],
            'invoice' => ['nullable', 'string'],
            'subscription' => ['nullable', 'string'],
            'tax_rates' => ['nullable', 'array', 'max:10'],
            'tax_rates.*' => ['string'],
            'period' => ['nullable', 'array'],
            'period.start' => ['required_with:period', 'integer'],
            'period.end' => ['required_with:period', 'integer', 'gte:period.start'],
            'metadata' => ['nullable', new Metadata],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function prepare(Request $request, array $data): array
    {
        foreach (['start', 'end'] as $edge) {
            if (isset($data['period'][$edge])) {
                $data['period'][$edge] = CarbonImmutable::createFromTimestampUTC((int) $data['period'][$edge]);
            }
        }

        $specs = $this->discountSpecs($request);

        if ($specs !== null) {
            $data['discounts'] = $specs;
        }

        return array_filter($data, fn ($value, $key) => $value !== null || in_array($key, ['description', 'metadata'], true), ARRAY_FILTER_USE_BOTH);
    }

    private function find(string $id): InvoiceItem
    {
        return InvoiceItem::query()->find($id) ?? throw BillingException::missing("No such invoice item: ':id'", replace: ['id' => $id]);
    }

    private function respond(InvoiceItem $item): JsonResponse
    {
        return InvoiceItemResource::make($item)->response()->setStatusCode(200);
    }
}
