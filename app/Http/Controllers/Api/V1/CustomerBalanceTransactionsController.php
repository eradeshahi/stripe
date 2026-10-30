<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Services\CustomerBalanceService;
use App\Billing\Support\Expand;
use App\Billing\Support\Page;
use App\Http\Controllers\Api\V1\Concerns\RejectsUnknownParameters;
use App\Http\Controllers\Controller;
use App\Http\Resources\CustomerBalanceTransactionResource;
use App\Http\Rules\Metadata;
use App\Models\Customer;
use App\Models\CustomerBalanceTransaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerBalanceTransactionsController extends Controller
{
    use RejectsUnknownParameters;

    private const EXPANDABLE = ['customer', 'invoice'];

    public function __construct(private readonly CustomerBalanceService $balances) {}

    public function index(Request $request, Customer $customer): JsonResponse
    {
        Expand::parse($request, self::EXPANDABLE, list: true);

        $query = $customer->balanceTransactions()->getQuery()->with(Expand::relations($request));

        return response()->json(Page::of($query, $request, CustomerBalanceTransactionResource::class, "/v1/customers/{$customer->id}/balance_transactions"));
    }

    public function store(Request $request, Customer $customer): JsonResponse
    {
        $this->rejectUnknown($request, ['amount', 'currency', 'description', 'metadata']);
        Expand::parse($request, self::EXPANDABLE);

        $data = $request->validate([
            'amount' => ['required', 'integer', 'between:-999999999999,999999999999'],
            'currency' => ['required', 'string', 'alpha', 'size:3'],
            'description' => ['nullable', 'string', 'max:350'],
            'metadata' => ['nullable', new Metadata],
        ]);

        $transaction = $this->balances->apply($customer, $data['amount'], CustomerBalanceService::ADJUSTMENT, $data['currency'], [
            'description' => $data['description'] ?? null,
            'metadata' => isset($data['metadata']) ? Metadata::normalize($data['metadata']) : null,
        ]);

        return $this->respond($request, $transaction);
    }

    public function show(Request $request, Customer $customer, string $transaction): JsonResponse
    {
        Expand::parse($request, self::EXPANDABLE);

        return $this->respond($request, $customer->balanceTransactions()->findOrFail($transaction));
    }

    public function update(Request $request, Customer $customer, string $transaction): JsonResponse
    {
        $this->rejectUnknown($request, ['description', 'metadata']);
        Expand::parse($request, self::EXPANDABLE);

        $data = $request->validate([
            'description' => ['nullable', 'string', 'max:350'],
            'metadata' => ['nullable', new Metadata],
        ]);

        $record = $customer->balanceTransactions()->findOrFail($transaction);

        if (array_key_exists('description', $data)) {
            $record->description = $data['description'];
        }

        if (array_key_exists('metadata', $data)) {
            $record->metadata = $data['metadata'] === null ? [] : Metadata::normalize(array_merge($record->metadata ?? [], $data['metadata']));
        }

        $record->save();

        return $this->respond($request, $record);
    }

    private function respond(Request $request, CustomerBalanceTransaction $transaction): JsonResponse
    {
        $transaction->load(Expand::relations($request));

        return (new CustomerBalanceTransactionResource($transaction))->response()->setStatusCode(200);
    }
}
