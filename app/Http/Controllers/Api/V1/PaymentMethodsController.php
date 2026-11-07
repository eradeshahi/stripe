<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\PaymentMethodService;
use App\Billing\Support\Expand;
use App\Billing\Support\Page;
use App\Http\Controllers\Api\V1\Concerns\RejectsUnknownParameters;
use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentMethodResource;
use App\Models\Customer;
use App\Models\PaymentMethod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentMethodsController extends Controller
{
    use RejectsUnknownParameters;

    private const EXPANDABLE = ['customer'];

    public function __construct(private readonly PaymentMethodService $methods) {}

    public function index(Request $request): JsonResponse
    {
        return $this->list($request, PaymentMethod::query()->when(Page::filter($request, 'customer'), fn ($q, $id) => $q->where('customer_id', $id)), '/v1/payment_methods');
    }

    public function forCustomer(Request $request, Customer $customer): JsonResponse
    {
        return $this->list($request, PaymentMethod::query()->where('customer_id', $customer->id), "/v1/customers/{$customer->id}/payment_methods");
    }

    public function show(Request $request, PaymentMethod $paymentMethod): PaymentMethodResource
    {
        Expand::parse($request, self::EXPANDABLE);

        return new PaymentMethodResource($paymentMethod->load(Expand::relations($request)));
    }

    public function showForCustomer(Request $request, Customer $customer, PaymentMethod $paymentMethod): PaymentMethodResource
    {
        if ($paymentMethod->customer_id !== $customer->id) {
            throw BillingException::missing("No such PaymentMethod: ':id'", replace: ['id' => $paymentMethod->id]);
        }

        return $this->show($request, $paymentMethod);
    }

    public function store(Request $request): JsonResponse
    {
        $this->rejectUnknown($request, ['type', 'provider', 'provider_reference', 'card', 'billing_details', 'metadata']);
        $this->rejectUnknownCardFields($request, ['brand', 'last4', 'exp_month', 'exp_year']);

        return $this->respond($this->methods->create($request->validate(PaymentMethodService::rules())));
    }

    public function update(Request $request, PaymentMethod $paymentMethod): JsonResponse
    {
        $this->rejectUnknown($request, ['billing_details', 'metadata', 'card']);
        $this->rejectUnknownCardFields($request, ['exp_month', 'exp_year']);

        $rules = PaymentMethodService::detailRules() + [
            'card' => ['nullable', 'array'],
            'card.exp_month' => ['nullable', 'integer', 'between:1,12'],
            'card.exp_year' => ['nullable', 'integer', 'between:2000,2200'],
        ];

        return $this->respond($this->methods->update($paymentMethod, $request->validate($rules)));
    }

    public function attach(Request $request, PaymentMethod $paymentMethod): JsonResponse
    {
        $this->rejectUnknown($request, ['customer']);

        $id = $request->validate(['customer' => ['required', 'string', 'max:64']])['customer'];
        $customer = Customer::query()->find($id)
            ?? throw BillingException::noSuch("No such customer: ':id'", 'customer', replace: ['id' => $id]);

        return $this->respond($this->methods->attach($paymentMethod, $customer));
    }

    public function detach(Request $request, PaymentMethod $paymentMethod): JsonResponse
    {
        $this->rejectUnknown($request, []);

        return $this->respond($this->methods->detach($paymentMethod));
    }

    private function list(Request $request, Builder $query, string $url): JsonResponse
    {
        Expand::parse($request, self::EXPANDABLE, list: true);

        $type = Page::filter($request, 'type');

        if ($type !== null && ! in_array($type, PaymentMethod::TYPES, true)) {
            throw BillingException::invalid('Invalid type filter.', 'type');
        }

        $query->with(Expand::relations($request))->when($type, fn ($q) => $q->where('type', $type));

        return response()->json(Page::of($query, $request, PaymentMethodResource::class, $url));
    }

    /**
     * A card number or CVC sent by mistake is refused, not silently dropped.
     *
     * @param  list<string>  $allowed
     */
    private function rejectUnknownCardFields(Request $request, array $allowed): void
    {
        $card = $request->input('card');

        foreach (is_array($card) ? array_keys($card) : [] as $key) {
            if (! in_array($key, $allowed, true)) {
                throw new BillingException('Received unknown parameter: card[:key]', param: "card[{$key}]", errorCode: 'parameter_unknown', replace: ['key' => $key]);
            }
        }
    }

    private function respond(PaymentMethod $method): JsonResponse
    {
        return (new PaymentMethodResource($method))->response()->setStatusCode(200);
    }
}
