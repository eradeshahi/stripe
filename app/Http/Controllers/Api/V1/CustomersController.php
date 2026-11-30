<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\CustomerService;
use App\Billing\Services\TestClockService;
use App\Billing\Support\CustomerSearch;
use App\Billing\Support\Expand;
use App\Billing\Support\Page;
use App\Http\Controllers\Api\V1\Concerns\RejectsUnknownParameters;
use App\Http\Controllers\Controller;
use App\Http\Resources\CustomerResource;
use App\Http\Rules\CountryCode;
use App\Http\Rules\Metadata;
use App\Http\Rules\TenantExists;
use App\Models\Customer;
use App\Models\DunningPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CustomersController extends Controller
{
    use RejectsUnknownParameters;

    private const FIELDS = [
        'name', 'email', 'phone', 'description', 'individual_name', 'business_name', 'external_id', 'address', 'shipping',
        'preferred_locales', 'tax_exempt', 'invoice_prefix', 'next_invoice_sequence', 'invoice_settings', 'metadata', 'dunning_policy',
    ];

    private const IGNORED = ['payment_method', 'source', 'marketing_attributions', 'tax'];

    public function __construct(private readonly CustomerService $customers, private readonly TestClockService $clocks) {}

    public function index(Request $request): JsonResponse
    {
        Expand::parse($request, ['test_clock', 'tax_ids'], list: true);

        $query = Customer::query()->where('guest', false)
            ->when(Page::filter($request, 'test_clock'), fn ($q, $id) => $q->where('test_clock_id', $id), fn ($q) => $q->whereNull('test_clock_id'))
            ->when(Page::filter($request, 'email'), fn ($q, $email) => $q->whereRaw('lower(email) = ?', [mb_strtolower($email)]))
            ->when(Page::filter($request, 'external_id'), fn ($q, $id) => $q->where('external_id', $id));

        return response()->json(Page::of($query, $request, CustomerResource::class));
    }

    public function search(Request $request): JsonResponse
    {
        $request->validate([
            'query' => ['required', 'string', 'max:1000'],
            'limit' => ['nullable', 'integer', 'between:1,100'],
            'page' => ['nullable', 'string', 'max:64'],
        ]);

        $limit = (int) $request->query('limit', 10);
        $offset = CustomerSearch::offset($request->query('page'));

        $query = Customer::query()->where('guest', false)->orderByDesc('id');
        CustomerSearch::apply($query, (string) $request->query('query'));

        $rows = $query->offset(max(0, $offset))->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;

        return response()->json([
            'object' => 'search_result',
            'url' => '/'.$request->path(),
            'has_more' => $hasMore,
            'next_page' => $hasMore ? base64_encode((string) ($offset + $limit)) : null,
            'data' => $rows->take($limit)->map(fn (Customer $c) => (new CustomerResource($c))->resolve($request))->all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->rejectUnknown($request, [...self::FIELDS, 'currency', 'balance', 'test_clock'], self::IGNORED);

        $data = $request->validate($this->rules() + [
            'currency' => ['nullable', 'string', 'alpha', 'size:3'],
            'balance' => ['nullable', 'integer', 'between:-999999999999,999999999999'],
            'test_clock' => ['nullable', 'string', 'max:64'],
        ]);

        if (isset($data['test_clock'])) {
            $data['test_clock_id'] = $this->clocks->forAttachment($data['test_clock'])->id;
        }

        unset($data['test_clock']);

        return $this->respond($this->customers->create($data));
    }

    public function show(Request $request, Customer $customer): JsonResponse
    {
        Expand::parse($request, ['test_clock', 'tax_ids']);

        if ($customer->trashed() && $customer->test_clock_id) {
            throw BillingException::missing("No such customer: ':id'", 'customer', replace: ['id' => $customer->id]);
        }

        return $customer->trashed() ? $this->deleted($customer) : $this->respond($customer);
    }

    public function update(Request $request, Customer $customer): JsonResponse
    {
        if ($request->has('balance')) {
            throw BillingException::invalid('The balance cannot be updated directly; create a customer balance transaction instead.', 'balance');
        }

        $this->rejectUnknown($request, [...self::FIELDS, 'currency'], self::IGNORED);

        $data = $request->validate($this->rules($customer) + ['currency' => ['nullable', 'string', 'alpha', 'size:3']]);

        if (isset($data['currency']) && $customer->currency !== null && $customer->currency !== strtolower($data['currency'])) {
            throw BillingException::invalid('You cannot change the currency of a customer that already has one.', 'currency');
        }

        return $this->respond($this->customers->update($customer, $data));
    }

    public function destroy(Customer $customer): JsonResponse
    {
        $this->customers->delete($customer);

        return $this->deleted($customer);
    }

    /** @return array<string, mixed> */
    private function rules(?Customer $customer = null): array
    {
        $address = fn (string $prefix) => [
            $prefix => ['nullable', 'array'],
            "{$prefix}.line1" => ['nullable', 'string', 'max:200'],
            "{$prefix}.line2" => ['nullable', 'string', 'max:200'],
            "{$prefix}.city" => ['nullable', 'string', 'max:100'],
            "{$prefix}.state" => ['nullable', 'string', 'max:100'],
            "{$prefix}.postal_code" => ['nullable', 'string', 'max:30'],
            "{$prefix}.country" => ['nullable', 'string', new CountryCode],
        ];

        return [
            'name' => ['nullable', 'string', 'max:256'],
            'email' => ['nullable', 'string', 'max:512', 'regex:/^[^@\s]+@[^@\s]+$/'],
            'phone' => ['nullable', 'string', 'max:20'],
            'description' => ['nullable', 'string', 'max:5000'],
            'individual_name' => ['nullable', 'string', 'max:150'],
            'business_name' => ['nullable', 'string', 'max:150'],
            'external_id' => ['nullable', 'string', 'max:255'],
            'tax_exempt' => ['nullable', Rule::in(['none', 'exempt', 'reverse'])],
            'next_invoice_sequence' => ['nullable', 'integer', 'min:1'],
            'preferred_locales' => ['nullable', 'array', 'max:10'],
            'preferred_locales.*' => ['string', 'max:20'],
            'metadata' => ['nullable', new Metadata],
            'dunning_policy' => ['nullable', 'string', new TenantExists(DunningPolicy::class)],
            'invoice_prefix' => ['nullable', 'regex:/^[A-Z0-9]{1,12}$/', function (string $attribute, mixed $value, \Closure $fail) use ($customer): void {
                $taken = Customer::withTrashed()->where('invoice_prefix', $value)->when($customer, fn ($q) => $q->whereKeyNot($customer->id))->exists();
                $taken && $fail('The invoice prefix is already in use.');
            }],
            'invoice_settings' => ['nullable', 'array'],
            'invoice_settings.custom_fields' => ['nullable', 'array', 'max:4'],
            'invoice_settings.custom_fields.*.name' => ['required', 'string', 'max:40'],
            'invoice_settings.custom_fields.*.value' => ['required', 'string', 'max:140'],
            'invoice_settings.default_payment_method' => ['nullable', 'string', 'max:255'],
            'invoice_settings.footer' => ['nullable', 'string', 'max:5000'],
            'invoice_settings.rendering_options' => ['nullable', 'array'],
            'invoice_settings.rendering_options.amount_tax_display' => ['nullable', Rule::in(['exclude_tax', 'include_inclusive_tax'])],
            ...$address('address'),
            'shipping' => ['nullable', 'array'],
            'shipping.name' => ['nullable', 'string', 'max:256'],
            'shipping.phone' => ['nullable', 'string', 'max:20'],
            ...$address('shipping.address'),
        ];
    }

    private function respond(Customer $customer): JsonResponse
    {
        return (new CustomerResource($customer))->response()->setStatusCode(200);
    }

    private function deleted(Customer $customer): JsonResponse
    {
        return response()->json(['id' => $customer->id, 'object' => 'customer', 'deleted' => true]);
    }
}
