<?php

namespace App\Billing\Services;

use App\Billing\Enums\PaymentStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Payments\GatewayCustomers;
use App\Billing\Payments\Gateways\GatewayCapability;
use App\Billing\Payments\Gateways\GatewayException;
use App\Billing\Payments\Gateways\GatewayResolver;
use App\Billing\Payments\Gateways\SetupRequest;
use App\Billing\Payments\PaymentResult;
use App\Billing\Support\BillingContext;
use App\Billing\Support\RedirectUrlGuard;
use App\Http\Rules\Metadata;
use App\Models\Account;
use App\Models\CheckoutSession;
use App\Models\Customer;
use App\Models\GatewayCustomer;
use App\Models\PaymentGateway;
use App\Models\PaymentMethod;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Checkout Sessions in mode=setup: the customer saves a method at the gateway's own page (Stripe Checkout), nothing
 * is charged. The return (verified server-to-server) and the gateway's signed webhook both save it through
 * PaymentMethodService::mirror(), whichever comes first.
 */
class SetupSessionService
{
    private const FIELDS = ['mode', 'customer', 'success_url', 'cancel_url', 'payment_gateway', 'currency', 'client_reference_id', 'metadata', 'expires_at'];

    public function __construct(
        private readonly CheckoutService $checkout,
        private readonly GatewayResolver $gateways,
        private readonly GatewayCustomers $gatewayCustomers,
        private readonly PaymentMethodService $methods,
        private readonly RedirectUrlGuard $redirects,
        private readonly BillingContext $context,
    ) {}

    /** POST /v1/checkout/sessions with mode=setup. Must be called outside a database transaction. */
    public function create(array $input): CheckoutSession
    {
        CouponService::rejectUnknownParameters($input, self::FIELDS);

        $data = Validator::validate($input, [
            'mode' => ['required', 'in:setup'],
            'customer' => ['required', 'string', 'max:64'],
            'success_url' => ['required', 'string'],
            'cancel_url' => ['nullable', 'string'],
            'payment_gateway' => ['nullable', 'string', 'max:40'],
            'currency' => ['nullable', 'string', 'alpha', 'size:3'],
            'client_reference_id' => ['nullable', 'string', 'max:200'],
            'metadata' => ['nullable', new Metadata],
            'expires_at' => ['nullable', 'integer'],
        ]);

        $customer = Customer::query()->find($data['customer'])
            ?? throw BillingException::noSuch("No such customer: ':id'", 'customer', replace: ['id' => $data['customer']]);

        return $this->start($customer, $this->redirects->assert($data['success_url'], 'success_url'), $this->redirects->assert($data['cancel_url'] ?? null, 'cancel_url'), $data);
    }

    /**
     * Opens the session at the gateway and returns it with its url. A gateway refusal leaves the session expired.
     *
     * @param  array<string, mixed>  $options  payment_gateway, currency, client_reference_id, metadata, expires_at
     */
    public function start(Customer $customer, string $successUrl, ?string $cancelUrl = null, array $options = []): CheckoutSession
    {
        $gateway = $this->gatewayFor($customer, $options['payment_gateway'] ?? null)
            ?? throw GatewayException::unavailable('No payment gateway can save payment methods for this customer. Connect Stripe, or name a connection with payment_gateway.', 'payment_gateway');
        $expiresAt = $this->checkout->expiry($options['expires_at'] ?? null);
        [$token, $hash] = CheckoutSession::newSecret();

        $session = CheckoutSession::create([
            'mode' => 'setup',
            'payment_status' => 'no_payment_required',
            'secret' => $token,
            'secret_hash' => $hash,
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'client_reference' => $options['client_reference_id'] ?? null,
            'customer_id' => $customer->id,
            'currency' => strtolower($options['currency'] ?? $customer->currency ?? 'usd'),
            'payment_gateway_id' => $gateway->id,
            'metadata' => Metadata::normalize($options['metadata'] ?? null) ?: null,
            'expires_at' => $expiresAt,
        ]);

        try {
            $result = $this->gateways->target($gateway)->driver->createSetup(new SetupRequest(
                $session, $customer->id, route('checkout.setup.return', ['token' => $token]), $cancelUrl ?? $successUrl, $expiresAt,
                $customer->email, $customer->name, $this->gatewayCustomers->reference($gateway->id, $customer->id),
            ));
        } catch (BillingException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);
            $result = PaymentResult::failed('provider_error', 'The payment gateway could not process the request.');
        }

        if ($result->status !== PaymentStatus::RequiresAction || $result->reference === null || ! $result->redirect?->isSafe() || $result->redirect->isPost()) {
            $session->update(['status' => 'expired']);

            throw new BillingException('The payment gateway could not open the page to save a payment method: :message', errorCode: 'payment_gateway_error', replace: ['message' => $result->failureMessage ?? '']);
        }

        DB::transaction(function () use ($session, $result, $gateway, $customer): void {
            $session->update(['provider_reference' => $result->reference, 'gateway_url' => $result->redirect->url]);
            $result->gatewayCustomer !== null && $this->gatewayCustomers->remember($gateway->id, $customer->id, $result->gatewayCustomer);
        });

        return $session->refresh();
    }

    /** Whether a setup session can be opened for the customer (the portal's "Add a card"). */
    public function available(Customer $customer): bool
    {
        return $this->gatewayFor($customer) !== null;
    }

    /**
     * The customer came back from the gateway (/c/setup/{token}). The gateway says whether a method was saved; the
     * browser only says which session came back. Returns where to send the customer.
     */
    public function handleReturn(string $token): ?string
    {
        $found = strlen($token) >= 40 ? CheckoutSession::withoutGlobalScopes()->where('secret_hash', hash('sha256', $token))->where('mode', 'setup')->first() : null;
        $account = $found ? Account::query()->find($found->account_id) : null;

        if (! $found || ! $account) {
            return null;
        }

        return $this->context->runAs($account, (bool) $found->livemode, function () use ($found): string {
            $session = $this->checkout->refresh(CheckoutSession::query()->findOrFail($found->id));
            $gateway = $session->isOpen() ? PaymentGateway::query()->find($session->payment_gateway_id) : null;

            if ($gateway && $gateway->definition()?->supports(GatewayCapability::Setup)) {
                try {
                    $notice = $this->gateways->target($gateway)->driver->verifySetup($session);
                } catch (Throwable $e) {
                    report($e);
                    $notice = null;
                }

                $notice && DB::transaction(fn () => $this->methods->mirror($gateway, $notice));
                $session->refresh();
            }

            return $session->status === 'complete' ? $session->successRedirect() : ($session->cancel_url ?? $session->successRedirect());
        });
    }

    /** The connection that already knows the customer, else the one of their default method, else the default or only one. */
    private function gatewayFor(Customer $customer, ?string $gatewayId = null): ?PaymentGateway
    {
        $usable = fn (?PaymentGateway $g): bool => $g !== null && $g->active && (bool) $g->definition()?->supports(GatewayCapability::Setup);

        if ($gatewayId !== null) {
            $gateway = PaymentGateway::query()->find($gatewayId);

            return $usable($gateway) ? $gateway : throw GatewayException::unavailable('This payment gateway is not active or cannot save payment methods.', 'payment_gateway');
        }

        $candidates = PaymentGateway::query()->where('active', true)->orderByDesc('is_default')->orderBy('created_at')->orderBy('id')->get()->filter($usable)->values();
        $default = PaymentMethod::query()->whereKey($customer->invoiceSettings()['default_payment_method'])->where('customer_id', $customer->id)->value('payment_gateway_id');
        $known = GatewayCustomer::query()->where('customer_id', $customer->id)->orderByDesc('id')->pluck('payment_gateway_id');

        foreach ($known->push($default)->filter() as $id) {
            if ($match = $candidates->firstWhere('id', $id)) {
                return $match;
            }
        }

        return $candidates->count() === 1 || $candidates->first()?->is_default ? $candidates->first() : null;
    }
}
