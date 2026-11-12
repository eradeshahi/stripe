<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Services\EventRecorder;
use App\Billing\Services\WebhookEndpointService;
use App\Billing\Support\EventCatalog;
use App\Billing\Support\Expand;
use App\Billing\Support\Page;
use App\Billing\Support\Patch;
use App\Http\Controllers\Api\V1\Concerns\RejectsUnknownParameters;
use App\Http\Controllers\Controller;
use App\Http\Resources\EventResource;
use App\Http\Resources\WebhookDeliveryResource;
use App\Http\Resources\WebhookEndpointResource;
use App\Http\Rules\Metadata;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class WebhookEndpointsController extends Controller
{
    use RejectsUnknownParameters;

    private const IGNORED = ['api_version', 'connect'];

    public function __construct(private readonly WebhookEndpointService $endpoints) {}

    public function index(Request $request): JsonResponse
    {
        Expand::parse($request, [], list: true);

        return response()->json(Page::of(WebhookEndpoint::query(), $request, WebhookEndpointResource::class));
    }

    public function show(WebhookEndpoint $webhookEndpoint): WebhookEndpointResource
    {
        return new WebhookEndpointResource($webhookEndpoint);
    }

    public function store(Request $request): JsonResponse
    {
        $this->rejectUnknown($request, ['url', 'enabled_events', 'description', 'metadata', 'api_version'], ['connect']);

        $data = $request->validate($this->rules(required: true) + [
            'api_version' => ['nullable', 'string', Rule::in([config('billing.api_version')])],
        ]);
        $data['metadata'] = Metadata::normalize($data['metadata'] ?? null);

        return (new WebhookEndpointResource($this->endpoints->create($data)))->response()->setStatusCode(200);
    }

    public function update(Request $request, WebhookEndpoint $webhookEndpoint): JsonResponse
    {
        $this->rejectUnknown($request, ['url', 'enabled_events', 'description', 'metadata', 'disabled'], self::IGNORED);

        $data = $request->validate($this->rules(required: false) + [
            'disabled' => ['nullable', Rule::in([true, false, 'true', 'false', 1, 0, '1', '0'])],
        ]);

        if (isset($data['disabled'])) {
            $data['disabled'] = filter_var($data['disabled'], FILTER_VALIDATE_BOOLEAN);
        }

        if ($request->has('metadata')) {
            $data['metadata'] = Patch::metadata($webhookEndpoint->metadata, $request->input('metadata'));
        }

        return (new WebhookEndpointResource($this->endpoints->update($webhookEndpoint, $data)))->response();
    }

    public function destroy(WebhookEndpoint $webhookEndpoint): JsonResponse
    {
        $this->endpoints->delete($webhookEndpoint);

        return response()->json(['id' => $webhookEndpoint->id, 'object' => 'webhook_endpoint', 'deleted' => true]);
    }

    public function rotateSecret(Request $request, WebhookEndpoint $webhookEndpoint): JsonResponse
    {
        $data = $request->validate(['expire_current_secret_in_hours' => ['nullable', 'integer', 'between:0,24']]);

        return (new WebhookEndpointResource(
            $this->endpoints->rotateSecret($webhookEndpoint, (int) ($data['expire_current_secret_in_hours'] ?? 24)),
        ))->response();
    }

    public function test(WebhookEndpoint $webhookEndpoint, EventRecorder $events): JsonResponse
    {
        $event = $events->recordTest($webhookEndpoint)->refresh();

        return (new EventResource($event))->response()->setStatusCode(200);
    }

    public function deliveries(Request $request, WebhookEndpoint $webhookEndpoint): JsonResponse
    {
        Expand::parse($request, ['attempts'], list: true);

        $query = WebhookDelivery::query()
            ->where('webhook_endpoint_id', $webhookEndpoint->id)
            ->when(Page::filter($request, 'status'), fn ($q, $status) => $q->where('status', $status))
            ->when(Page::filter($request, 'event'), fn ($q, $event) => $q->where('event_id', $event));

        if (Expand::has($request, 'attempts')) {
            $query->with('deliveryAttempts');
        }

        return response()->json(Page::of($query, $request, WebhookDeliveryResource::class, "/v1/webhook_endpoints/{$webhookEndpoint->id}/deliveries"));
    }

    /** @return array<string, mixed> */
    private function rules(bool $required): array
    {
        $presence = $required ? ['required'] : ['sometimes'];

        return [
            'url' => [...$presence, 'string', 'max:2048'],
            'enabled_events' => [...$presence, 'array', 'min:1', 'max:100'],
            'enabled_events.*' => ['bail', 'string', function (string $attribute, mixed $value, \Closure $fail): void {
                EventCatalog::isValidSelector($value) || $fail("Invalid event type: {$value}");
            }],
            'description' => ['nullable', 'string', 'max:5000'],
            'metadata' => ['nullable', new Metadata],
        ];
    }
}
