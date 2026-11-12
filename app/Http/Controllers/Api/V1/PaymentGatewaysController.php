<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Payments\Gateways\GatewayDefinition;
use App\Billing\Payments\Gateways\GatewayException;
use App\Billing\Payments\Gateways\GatewayRegistry;
use App\Billing\Services\PaymentGatewayService;
use App\Billing\Support\Expand;
use App\Billing\Support\Page;
use App\Http\Controllers\Api\V1\Concerns\RejectsUnknownParameters;
use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentGatewayResource;
use App\Models\PaymentGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The account's own gateway connections. Credentials are write-only; responses carry masked hints. */
class PaymentGatewaysController extends Controller
{
    use RejectsUnknownParameters;

    private const FIELDS = ['name', 'credentials', 'active', 'is_default', 'currencies', 'metadata'];

    public function __construct(private readonly PaymentGatewayService $gateways) {}

    /** The installed drivers and what each needs; no secrets involved. */
    public function drivers(GatewayRegistry $registry): JsonResponse
    {
        return response()->json([
            'object' => 'list',
            'data' => array_values(array_map(fn (GatewayDefinition $d) => $d->toArray(), $registry->definitions())),
            'has_more' => false,
            'url' => '/v1/payment_gateways/drivers',
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        Expand::parse($request, [], list: true);

        return response()->json(Page::of(PaymentGateway::query(), $request, PaymentGatewayResource::class));
    }

    public function show(PaymentGateway $paymentGateway): PaymentGatewayResource
    {
        return new PaymentGatewayResource($paymentGateway);
    }

    public function store(Request $request): JsonResponse
    {
        $this->rejectUnknown($request, ['driver', ...self::FIELDS]);

        return (new PaymentGatewayResource($this->gateways->create($request->all())))->response()->setStatusCode(200);
    }

    public function update(Request $request, PaymentGateway $paymentGateway): PaymentGatewayResource
    {
        $this->rejectUnknown($request, self::FIELDS);

        return new PaymentGatewayResource($this->gateways->update($paymentGateway, $request->all()));
    }

    /** Creates (or replaces) the webhook endpoint at the gateway; a refusal is stored on the connection and answered 400. */
    public function registerWebhook(Request $request, PaymentGateway $paymentGateway): PaymentGatewayResource
    {
        $this->rejectUnknown($request, []);
        $gateway = $this->gateways->registerWebhook($paymentGateway);

        if ($gateway->webhook_registration['status'] !== 'registered') {
            throw GatewayException::registrationFailed((string) $gateway->webhook_registration['error']);
        }

        return new PaymentGatewayResource($gateway);
    }

    public function destroy(PaymentGateway $paymentGateway): JsonResponse
    {
        $this->gateways->delete($paymentGateway);

        return response()->json(['id' => $paymentGateway->id, 'object' => 'payment_gateway', 'deleted' => true]);
    }
}
