<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\EventRecorder;
use App\Billing\Support\Page;
use App\Http\Controllers\Api\V1\Concerns\RejectsUnknownParameters;
use App\Http\Controllers\Controller;
use App\Http\Resources\TaxIdResource;
use App\Models\Customer;
use App\Models\CustomerTaxId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CustomerTaxIdsController extends Controller
{
    use RejectsUnknownParameters;

    public function __construct(private readonly EventRecorder $events) {}

    public function index(Request $request, Customer $customer): JsonResponse
    {
        return response()->json(Page::of($customer->taxIds()->getQuery(), $request, TaxIdResource::class, "/v1/customers/{$customer->id}/tax_ids"));
    }

    public function store(Request $request, Customer $customer): JsonResponse
    {
        $this->rejectUnknown($request, ['type', 'value']);

        $data = $request->validate([
            'type' => ['required', 'string', 'regex:/^[a-z_]{2,40}$/'],
            'value' => ['required', 'string', 'max:255'],
        ]);

        $taxId = DB::transaction(function () use ($customer, $data): CustomerTaxId {
            Customer::query()->lockForUpdate()->findOrFail($customer->getKey());

            if ($customer->taxIds()->count() >= CustomerTaxId::MAX_PER_CUSTOMER) {
                throw BillingException::invalid('A customer can have at most :max tax IDs.', 'value', replace: ['max' => CustomerTaxId::MAX_PER_CUSTOMER]);
            }

            $taxId = $customer->taxIds()->create($data + ['country' => CustomerTaxId::countryFor($data['type'])]);
            $this->events->record('customer.tax_id.created', $taxId);

            return $taxId;
        });

        return (new TaxIdResource($taxId))->response()->setStatusCode(200);
    }

    public function show(Customer $customer, string $taxid): JsonResponse
    {
        return (new TaxIdResource($customer->taxIds()->findOrFail($taxid)))->response()->setStatusCode(200);
    }

    public function destroy(Customer $customer, string $taxid): JsonResponse
    {
        $record = $customer->taxIds()->findOrFail($taxid);

        DB::transaction(function () use ($record): void {
            $record->delete();
            $this->events->record('customer.tax_id.deleted', $record);
        });

        return response()->json(['id' => $record->id, 'object' => 'tax_id', 'deleted' => true]);
    }
}
