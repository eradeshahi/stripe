<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\TaxRegistrationService;
use App\Billing\Support\Page;
use App\Http\Controllers\Api\V1\Concerns\RejectsUnknownParameters;
use App\Http\Controllers\Controller;
use App\Http\Resources\TaxRegistrationResource;
use App\Models\TaxRegistration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TaxRegistrationsController extends Controller
{
    use RejectsUnknownParameters;

    public function __construct(private readonly TaxRegistrationService $registrations) {}

    public function index(Request $request): JsonResponse
    {
        $status = Page::filter($request, 'status') ?? 'all';

        if (! in_array($status, ['all', 'active', 'expired', 'scheduled'], true)) {
            throw BillingException::invalid('Invalid status filter.', 'status');
        }

        $query = TaxRegistration::query()->when($status !== 'all', fn ($q) => match ($status) {
            'scheduled' => $q->where('active_from', '>', now()),
            'expired' => $q->where('active_from', '<=', now())->whereNotNull('expires_at')->where('expires_at', '<=', now()),
            default => $q->where('active_from', '<=', now())->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now())),
        });

        return response()->json(Page::of($query, $request, TaxRegistrationResource::class));
    }

    public function show(string $registration): TaxRegistrationResource
    {
        return new TaxRegistrationResource($this->find($registration));
    }

    public function store(Request $request): JsonResponse
    {
        $this->rejectUnknown($request, ['country', 'state', 'country_options', 'active_from', 'expires_at']);

        return (new TaxRegistrationResource($this->registrations->create($request->except('expand'))))->response()->setStatusCode(200);
    }

    public function update(Request $request, string $registration): JsonResponse
    {
        $this->rejectUnknown($request, ['active_from', 'expires_at']);

        return (new TaxRegistrationResource($this->registrations->update($this->find($registration), $request->except('expand'))))->response()->setStatusCode(200);
    }

    private function find(string $id): TaxRegistration
    {
        return TaxRegistration::query()->find($id) ?? throw BillingException::missing("No such tax registration: ':id'", replace: ['id' => $id]);
    }
}
