<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Services\CreditGrantService;
use App\Billing\Support\Amount;
use App\Billing\Support\Expand;
use App\Billing\Support\Page;
use App\Billing\Support\Timestamp;
use App\Http\Controllers\Api\V1\Concerns\ParsesSubscriptionInput;
use App\Http\Controllers\Api\V1\Concerns\RejectsUnknownParameters;
use App\Http\Controllers\Controller;
use App\Http\Resources\CreditGrantResource;
use App\Http\Rules\Metadata;
use App\Http\Rules\TenantExists;
use App\Models\CreditGrant;
use App\Models\Customer;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CreditGrantsController extends Controller
{
    use ParsesSubscriptionInput, RejectsUnknownParameters;

    private const EXPANDABLE = ['customer'];

    public function __construct(private readonly CreditGrantService $grants) {}

    public function index(Request $request): JsonResponse
    {
        Expand::parse($request, self::EXPANDABLE, list: true);

        $request->validate(['customer' => ['nullable', 'string', new TenantExists(Customer::class)]]);

        $query = CreditGrant::query()->with('customer')
            ->when($request->query('customer'), fn ($q, $customer) => $q->where('customer_id', $customer));

        return response()->json(Page::of($query, $request, CreditGrantResource::class));
    }

    public function store(Request $request): JsonResponse
    {
        $this->rejectUnknown($request, ['customer', 'amount', 'applicability_config', 'category', 'effective_at', 'expires_at', 'name', 'priority', 'metadata']);
        Expand::parse($request, self::EXPANDABLE);

        $data = validator($this->input($request), [
            'customer' => ['required', 'string', new TenantExists(Customer::class)],
            'amount' => ['required', 'array'],
            'amount.type' => ['required', Rule::in(['monetary'])],
            'amount.monetary' => ['required', 'array'],
            'amount.monetary.currency' => ['required', 'string', 'alpha', 'size:3'],
            'amount.monetary.value' => ['required', 'integer', 'min:1', 'max:'.Amount::MAX],
            'applicability_config' => ['nullable', 'array'],
            'applicability_config.scope' => ['required_with:applicability_config', 'array'],
            'applicability_config.scope.price_type' => ['required_with:applicability_config.scope', Rule::in(CreditGrantService::SCOPES)],
            'category' => ['required', Rule::in(CreditGrantService::CATEGORIES)],
            'effective_at' => ['nullable', 'integer', 'min:1', 'max:'.Timestamp::MAX],
            'expires_at' => ['nullable', 'integer', 'min:1', 'max:'.Timestamp::MAX],
            'name' => ['nullable', 'string', 'max:100'],
            'priority' => ['nullable', 'integer', 'between:0,100'],
            'metadata' => ['nullable', new Metadata],
        ])->validate();

        $grant = $this->grants->create(Customer::query()->findOrFail($data['customer']), [
            'amount' => (int) $data['amount']['monetary']['value'],
            'currency' => $data['amount']['monetary']['currency'],
            'category' => $data['category'],
            'scope' => $data['applicability_config']['scope']['price_type'] ?? 'metered',
            'priority' => isset($data['priority']) ? (int) $data['priority'] : 50,
            'name' => $data['name'] ?? null,
            'effective_at' => $this->time($data['effective_at'] ?? null),
            'expires_at' => $this->time($data['expires_at'] ?? null),
            'metadata' => Metadata::normalize($data['metadata'] ?? null),
        ]);

        return $this->respond($request, $grant);
    }

    public function show(Request $request, CreditGrant $creditGrant): JsonResponse
    {
        Expand::parse($request, self::EXPANDABLE);

        return $this->respond($request, $creditGrant);
    }

    public function update(Request $request, CreditGrant $creditGrant): JsonResponse
    {
        $this->rejectUnknown($request, ['expires_at', 'metadata']);
        Expand::parse($request, self::EXPANDABLE);

        $input = $this->input($request);
        $data = validator($input, [
            'expires_at' => ['nullable', 'integer', 'min:1', 'max:'.Timestamp::MAX],
            'metadata' => ['nullable', new Metadata],
        ])->validate();

        $changes = [];

        if (array_key_exists('expires_at', $input)) {
            $changes['expires_at'] = $this->time($data['expires_at'] ?? null);
        }

        if (array_key_exists('metadata', $input)) {
            $changes['metadata'] = $data['metadata'] ?? null;
        }

        return $this->respond($request, $this->grants->update($creditGrant, $changes));
    }

    public function expire(Request $request, CreditGrant $creditGrant): JsonResponse
    {
        $this->rejectUnknown($request, []);
        Expand::parse($request, self::EXPANDABLE);

        return $this->respond($request, $this->grants->expire($creditGrant));
    }

    public function void(Request $request, CreditGrant $creditGrant): JsonResponse
    {
        $this->rejectUnknown($request, []);
        Expand::parse($request, self::EXPANDABLE);

        return $this->respond($request, $this->grants->void($creditGrant));
    }

    private function respond(Request $request, CreditGrant $grant): JsonResponse
    {
        $grant->load(array_unique(['customer', ...Expand::relations($request)]));

        return CreditGrantResource::make($grant)->response()->setStatusCode(200);
    }

    private function time(mixed $timestamp): ?CarbonImmutable
    {
        return $timestamp === null ? null : CarbonImmutable::createFromTimestampUTC((int) $timestamp);
    }
}
