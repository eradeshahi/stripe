<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Services\EventRecorder;
use App\Billing\Support\Expand;
use App\Billing\Support\Page;
use App\Http\Controllers\Controller;
use App\Http\Resources\CustomerResource;
use App\Http\Rules\Metadata;
use App\Models\Customer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Reference implementation of the API conventions; see docs/PLAN.md section 2.2. */
class CustomersController extends Controller
{
    public function __construct(private readonly EventRecorder $events) {}

    public function index(Request $request): JsonResponse
    {
        Expand::parse($request, [], list: true);

        $query = Customer::query()
            ->when($request->query('email'), fn ($q, $email) => $q->where('email', $email))
            ->when($request->query('external_id'), fn ($q, $id) => $q->where('external_id', $id));

        return response()->json(Page::of($query, $request, CustomerResource::class));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:256'],
            'email' => ['nullable', 'email', 'max:512'],
            'external_id' => ['nullable', 'string', 'max:255'],
            'currency' => ['nullable', 'string', 'alpha', 'size:3'],
            'metadata' => ['nullable', new Metadata],
        ]);

        $customer = Customer::create([
            ...$data,
            'currency' => isset($data['currency']) ? strtolower($data['currency']) : null,
            'metadata' => Metadata::normalize($data['metadata'] ?? null),
        ]);

        $this->events->record('customer.created', $customer);

        return (new CustomerResource($customer))->response()->setStatusCode(200);
    }

    public function show(Request $request, Customer $customer): CustomerResource
    {
        Expand::parse($request, []);

        return new CustomerResource($customer);
    }
}
