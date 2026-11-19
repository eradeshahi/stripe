<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\MeterEventIngestor;
use App\Billing\Support\BillingContext;
use App\Http\Controllers\Controller;
use App\Http\Resources\MeterEventResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MeterEventsController extends Controller
{
    public function __construct(private readonly MeterEventIngestor $ingestor) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'event_name' => ['required', 'string', 'max:100'],
            'payload' => ['required', 'array', 'max:20'],
            'identifier' => ['nullable', 'string', 'max:100'],
            'timestamp' => ['nullable', 'integer', 'min:0'],
        ]);

        $payload = [];

        foreach ($data['payload'] as $key => $value) {
            if (strlen((string) $key) > 100 || (is_string($value) && strlen($value) > 500)) {
                throw BillingException::invalid("The payload entry ':key' is too long (key 100, value 500 characters).", "payload[{$key}]", replace: ['key' => substr((string) $key, 0, 100)]);
            }

            if (! is_scalar($value) && $value !== null) {
                throw BillingException::invalid("The payload value for ':key' must be a string.", "payload[{$key}]", replace: ['key' => $key]);
            }

            $payload[(string) $key] = is_bool($value) ? ($value ? 'true' : 'false') : ($value === null ? null : (string) $value);
        }

        return (new MeterEventResource($this->ingestor->ingest([...$data, 'payload' => $payload])))->response()->setStatusCode(200);
    }

    public function adjust(Request $request): JsonResponse
    {
        $data = $request->validate([
            'event_name' => ['required', 'string', 'max:100'],
            'type' => ['required', 'in:cancel'],
            'cancel' => ['required', 'array'],
            'cancel.identifier' => ['required', 'string', 'max:100'],
        ]);

        $this->ingestor->cancel($data['event_name'], $data['cancel']['identifier']);

        return response()->json([
            'object' => 'billing.meter_event_adjustment',
            'livemode' => app(BillingContext::class)->livemode(),
            'status' => 'complete',
            'event_name' => $data['event_name'],
            'type' => 'cancel',
            'cancel' => ['identifier' => $data['cancel']['identifier']],
        ]);
    }
}
