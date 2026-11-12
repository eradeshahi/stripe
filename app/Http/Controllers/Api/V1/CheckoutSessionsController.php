<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\CheckoutService;
use App\Billing\Services\SetupSessionService;
use App\Billing\Support\Expand;
use App\Billing\Support\Page;
use App\Http\Controllers\Api\V1\Concerns\HandlesCatalogRequests;
use App\Http\Controllers\Api\V1\Concerns\ParsesSubscriptionInput;
use App\Http\Controllers\Controller;
use App\Http\Resources\CheckoutSessionItemResource;
use App\Http\Resources\CheckoutSessionResource;
use App\Models\CheckoutSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CheckoutSessionsController extends Controller
{
    use HandlesCatalogRequests, ParsesSubscriptionInput;

    private const EXPANDABLE = ['line_items', 'customer', 'subscription', 'invoice', 'payment_method'];

    public function __construct(private readonly CheckoutService $checkout, private readonly SetupSessionService $setups) {}

    public function index(Request $request): JsonResponse
    {
        Expand::parse($request, self::EXPANDABLE, list: true);

        foreach (['status' => ['open', 'complete', 'expired'], 'payment_status' => ['paid', 'unpaid', 'no_payment_required']] as $filter => $values) {
            if ($request->query($filter) !== null && ! in_array($request->query($filter), $values, true)) {
                throw BillingException::invalid('Invalid :filter filter.', $filter, replace: ['filter' => $filter]);
            }
        }

        $query = CheckoutSession::query()
            ->with(array_diff(Expand::relations($request), ['lineItems']))
            ->when($request->query('customer'), fn ($q, $id) => $q->where('customer_id', $id))
            ->when($request->query('subscription'), fn ($q, $id) => $q->where('subscription_id', $id))
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->when($request->query('payment_status'), fn ($q, $status) => $q->where('payment_status', $status))
            ->when($request->query('client_reference_id'), fn ($q, $ref) => $q->where('client_reference', $ref))
            ->when($request->query('payment_link'), fn ($q, $id) => $q->where('payment_link_id', $id));

        return response()->json(Page::of($query, $request, CheckoutSessionResource::class));
    }

    public function store(Request $request): JsonResponse
    {
        $input = $this->input($request);
        $session = $this->mutate($request, self::EXPANDABLE, fn () => ($input['mode'] ?? null) === 'setup' ? $this->setups->create($input) : $this->checkout->create($input));

        return $this->respond($session);
    }

    public function show(Request $request, CheckoutSession $session): JsonResponse
    {
        Expand::parse($request, self::EXPANDABLE);

        return $this->respond($this->checkout->refresh($session));
    }

    public function expire(Request $request, CheckoutSession $session): JsonResponse
    {
        $session = $this->mutate($request, self::EXPANDABLE, fn () => $this->checkout->expire($session));

        return $this->respond($session);
    }

    public function lineItems(Request $request, CheckoutSession $session): JsonResponse
    {
        Expand::parse($request, ['price'], list: true);
        $items = $session->items()->with(Expand::has($request, 'price') ? ['price'] : [])->get();

        return response()->json([
            'object' => 'list',
            'data' => CheckoutSessionItemResource::collection($items)->resolve($request),
            'has_more' => false,
            'url' => "/v1/checkout/sessions/{$session->id}/line_items",
        ]);
    }

    private function respond(CheckoutSession $session): JsonResponse
    {
        return CheckoutSessionResource::make($session)->response()->setStatusCode(200);
    }
}
