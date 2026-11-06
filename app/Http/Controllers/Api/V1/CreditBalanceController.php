<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Services\CreditGrantService;
use App\Billing\Support\Page;
use App\Http\Controllers\Controller;
use App\Http\Resources\CreditBalanceTransactionResource;
use App\Http\Rules\TenantExists;
use App\Models\CreditBalanceTransaction;
use App\Models\CreditGrant;
use App\Models\Customer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The read side of the credit ledger: the balance summary and the balance transactions. */
class CreditBalanceController extends Controller
{
    public function __construct(private readonly CreditGrantService $grants) {}

    public function summary(Request $request): JsonResponse
    {
        $data = $request->validate([
            'customer' => ['required', 'string', new TenantExists(Customer::class)],
            'currency' => ['nullable', 'string', 'alpha', 'size:3'],
            'filter' => ['nullable', 'array'],
            'filter.type' => ['required_with:filter', Rule::in(['applicability_scope'])],
            'filter.applicability_scope' => ['required_with:filter', 'array'],
            'filter.applicability_scope.price_type' => ['required_with:filter', Rule::in(CreditGrantService::SCOPES)],
        ]);

        $customer = Customer::query()->findOrFail($data['customer']);
        $balances = array_map(fn (array $balance) => [
            'available_balance' => CreditBalanceTransactionResource::monetary($balance['available'], $balance['currency']),
            'ledger_balance' => CreditBalanceTransactionResource::monetary($balance['ledger'], $balance['currency']),
        ], $this->grants->summary($customer, $data['currency'] ?? null, $data['filter']['applicability_scope']['price_type'] ?? null));

        return response()->json([
            'object' => 'billing.credit_balance_summary',
            'balances' => $balances,
            'customer' => $customer->id,
            'livemode' => (bool) $customer->livemode,
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'customer' => ['required', 'string', new TenantExists(Customer::class)],
            'credit_grant' => ['nullable', 'string', new TenantExists(CreditGrant::class)],
        ]);

        $this->grants->sweepExpired($data['customer']);

        $query = CreditBalanceTransaction::query()->with('customer')->where('customer_id', $data['customer'])
            ->when($data['credit_grant'] ?? null, fn ($q, $grant) => $q->where('credit_grant_id', $grant));

        return response()->json(Page::of($query, $request, CreditBalanceTransactionResource::class));
    }

    public function show(CreditBalanceTransaction $creditBalanceTransaction): CreditBalanceTransactionResource
    {
        return new CreditBalanceTransactionResource($creditBalanceTransaction->load('customer'));
    }
}
