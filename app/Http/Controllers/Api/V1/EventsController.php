<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\WebhookEndpointService;
use App\Billing\Support\BillingContext;
use App\Billing\Support\Page;
use App\Http\Controllers\Controller;
use App\Http\Resources\EventResource;
use App\Http\Resources\WebhookDeliveryResource;
use App\Models\Event;
use App\Models\WebhookEndpoint;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EventsController extends Controller
{
    public function __construct(private readonly BillingContext $context) {}

    public function index(Request $request): JsonResponse
    {
        // Not indexable on purpose: the retention range must not pull the planner off the (account_id, livemode, id) page index.
        $query = Event::query()
            ->where(DB::raw('coalesce(created_at, created_at)'), '>=', now()->subDays((int) config('billing.webhooks.event_retention_days')));

        $type = $request->query('type');
        $types = $request->query('types');

        if ($type !== null && $types !== null) {
            throw BillingException::invalid('You may pass only one of type and types.', 'types');
        }

        if ($type !== null) {
            $this->filterType($query, $type);
        }

        if ($types !== null) {
            if (! is_array($types) || count($types) > 20 || array_filter($types, fn ($t) => ! is_string($t) || $t === '')) {
                throw BillingException::invalid('types must be a list of at most 20 event type names.', 'types');
            }

            $query->whereIn('type', $types);
        }

        if (($success = $request->query('delivery_success')) !== null) {
            $this->filterDeliverySuccess($query, filter_var($success, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? throw BillingException::invalid('delivery_success must be a boolean.', 'delivery_success'));
        }

        return response()->json(Page::of($query, $request, EventResource::class));
    }

    public function show(Event $event): EventResource
    {
        return new EventResource($event);
    }

    /** POST /v1/events/{event}/resend {webhook_endpoint} */
    public function resend(Request $request, Event $event, WebhookEndpointService $endpoints): JsonResponse
    {
        $data = $request->validate(['webhook_endpoint' => ['required', 'string']]);

        $endpoint = WebhookEndpoint::query()->find($data['webhook_endpoint'])
            ?? throw BillingException::noSuch("No such webhook_endpoint: ':id'", 'webhook_endpoint', replace: ['id' => $data['webhook_endpoint']]);

        return (new WebhookDeliveryResource($endpoints->resend($event, $endpoint)))->response()->setStatusCode(200);
    }

    private function filterType(Builder $query, mixed $type): void
    {
        if (! is_string($type) || ! preg_match('/^[a-z0-9_.*]{1,100}$/', $type)) {
            throw BillingException::invalid('Invalid type filter.', 'type');
        }

        if (! str_contains($type, '*')) {
            $query->where('type', $type);

            return;
        }

        $pattern = str_replace('*', '%', preg_replace('/([!_%])/', '!$1', $type));
        $query->whereRaw("type like ? escape '!'", [$pattern]);
    }

    private function filterDeliverySuccess(Builder $query, bool $success): void
    {
        // A failure no longer counts once a later delivery of the event to that endpoint succeeded (e.g. a resend).
        $failed = fn (Builder $q) => $q->where('status', 'failed')->whereNotExists(fn ($ok) => $ok->from('webhook_deliveries as ok')
            ->whereColumn('ok.event_id', 'webhook_deliveries.event_id')
            ->whereColumn('ok.webhook_endpoint_id', 'webhook_deliveries.webhook_endpoint_id')
            ->where('ok.status', 'succeeded'));

        if ($success) {
            $query->where('pending_webhooks', 0)->whereDoesntHave('deliveries', $failed);
        } else {
            $query->where(fn (Builder $q) => $q->where('pending_webhooks', '>', 0)->orWhereHas('deliveries', $failed));
        }
    }
}
