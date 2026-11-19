<?php

namespace App\Billing\Services;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\PaymentStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Payments\GatewayCustomers;
use App\Billing\Payments\Gateways\GatewayCapability;
use App\Billing\Payments\Gateways\GatewayResolver;
use App\Billing\Payments\Gateways\GatewayTarget;
use App\Billing\Payments\Gateways\PaymentRequest;
use App\Billing\Payments\Gateways\RefundNotice;
use App\Billing\Payments\PaymentManager;
use App\Billing\Payments\PaymentResult;
use App\Billing\Payments\RefundRecorder;
use App\Billing\Payments\RefundStatus;
use App\Billing\Support\BillingContext;
use App\Models\Account;
use App\Models\CustomerBalanceTransaction;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Payment;
use App\Models\PaymentGateway;
use App\Models\PaymentMethod;
use App\Models\ProviderCallback;
use App\Models\Refund;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;

/**
 * Every payment path (start, return, webhook, off-session) ends in settle()/apply(): amount and currency checks,
 * row locks, the invoice paid once, events once. Drivers are only ever called with no transaction of ours open.
 */
class PaymentService
{
    /** A payment row that never got a provider answer is considered abandoned after this many minutes. */
    private const STALE_PENDING_MINUTES = 5;

    /** An off-session charge the provider accepted but never settled is retried after this many hours. */
    private const STALE_CHARGE_HOURS = 72;

    public function __construct(
        private readonly PaymentManager $providers,
        private readonly GatewayResolver $gateways,
        private readonly InvoiceService $invoices,
        private readonly DunningService $dunning,
        private readonly EventRecorder $events,
        private readonly BillingContext $context,
        private readonly PaymentMethodService $methods,
        private readonly RefundRecorder $refunds,
        private readonly GatewayCustomers $gatewayCustomers,
    ) {}

    /**
     * Customer-present payment: returns the payment with a redirect_url to send the customer to. Calling it again for
     * the same open invoice returns the still-valid payment instead of a second gateway session. Without a gateway
     * able to collect it throws payment_gateway_unavailable. Must be called outside a database transaction.
     *
     * @param  ?string  $provider  an explicit platform provider (API `provider`)
     * @param  array{return_url?: ?string, payment_gateway?: ?string}  $options
     */
    public function start(Invoice $invoice, ?string $provider = null, array $options = []): Payment
    {
        if (! $invoice->isOpen() || $invoice->amount_remaining <= 0) {
            throw BillingException::state('Only open invoices with an amount remaining can be paid.');
        }

        $target = $this->gateways->forPayment($invoice->currency, $invoice->amount_remaining, $options['payment_gateway'] ?? null, $provider);
        $destination = $options['return_url'] ?? null;
        $payment = $this->reserve($invoice, $target, reuse: true, returnUrl: $destination);

        if ($payment->status !== PaymentStatus::Pending) {
            return $payment;
        }

        $returnUrl = $payment->return_token ? route('payments.return', ['token' => $payment->return_token]) : $destination;

        return $this->settle($payment, fn () => $target->driver->createPayment(PaymentRequest::for($payment, $invoice, $returnUrl, $destination)), countAttempt: false);
    }

    /**
     * Customer-absent payment for charge_automatically invoices (renewals and dunning retries), charging the
     * subscription's default payment method, else the customer's. A charge the provider still has in flight is
     * not repeated: its callback settles it.
     */
    public function collectOffSession(Invoice $invoice, ?GatewayTarget $target = null): Payment
    {
        if ($inFlight = $this->inFlightCharge($invoice->id)) {
            return $inFlight;
        }

        // Given up on: canceled, so money that still arrives for it pays the invoice or is flagged for a refund.
        $this->charges($invoice->id)->update(['status' => PaymentStatus::Canceled]);

        $method = $this->methods->forInvoice($invoice);
        $target ??= $this->gateways->offSession($invoice, $method) ?? $this->gateways->platformTarget();
        $payment = $this->reserve($invoice, $target, reuse: false, method: $method);

        return $this->settle($payment, function () use ($target, $payment, $invoice, $method): PaymentResult {
            $result = $target->driver->chargeOffSession(PaymentRequest::for($payment, $invoice), $method);

            return $result->status === PaymentStatus::RequiresAction
                ? PaymentResult::failed('authentication_required', 'The payment needs the customer; it cannot be charged off-session.', $result->reference)
                : $result;
        });
    }

    /**
     * Inbound platform provider callback (/webhooks/payments/{provider}). Order matters: authenticate, decode, find
     * the payment (unscoped, the only place that is allowed to), then do everything else inside its account and mode.
     */
    public function handleWebhook(string $provider, Request $request): Payment
    {
        if (! in_array($provider, $this->providers->available(), true)) {
            throw BillingException::missing("Unknown payment provider ':provider'.", replace: ['provider' => $provider]);
        }

        // The callback must be signed with the secret of the mode its payment belongs to.
        $result = null;
        $trustedModes = [];
        $failure = null;

        foreach ([true, false] as $mode) {
            try {
                $parsed = $this->providers->driver($provider, $mode)->verifyWebhook($request);
                $trustedModes[] = $mode;
                $result ??= $parsed;
            } catch (BillingException $e) {
                if (! in_array($e->status, [401, 403], true)) {
                    throw $e;
                }

                $failure ??= $e;
            }
        }

        if ($result === null) {
            throw $failure;
        }

        $found = Payment::withoutGlobalScopes()
            ->where('provider', $provider)
            ->whereNull('payment_gateway_id')
            ->when(
                $result->paymentId,
                fn ($q, $id) => $q->where('id', $id),
                fn ($q) => $q->where('provider_reference', $result->reference),
            )
            ->first();

        $account = $found ? Account::query()->find($found->account_id) : null;

        if (! $found || ! $account || ! in_array((bool) $found->livemode, $trustedModes, true) || ($result->reference && $found->provider_reference && $found->provider_reference !== $result->reference)) {
            throw BillingException::missing('No such payment.');
        }

        $callbackId = $result->callbackId ?? hash('sha256', $request->header('X-Timestamp').'.'.$request->getContent());

        return $this->context->runAs($account, (bool) $found->livemode, fn (): Payment => DB::transaction(function () use ($provider, $result, $found, $callbackId): Payment {
            if (! $this->ledger($provider, $callbackId, $found)) {
                throw new BillingException('This callback was already processed.', status: 409, errorCode: 'callback_replayed');
            }

            return $this->apply(Payment::query()->findOrFail($found->id), $result);
        }));
    }

    /**
     * Inbound webhook of a merchant connection (/webhooks/gateways/{pgw_id}), authenticated by its driver with the
     * connection's own credentials. Events about payments that are not ours, and replays, are acknowledged and ignored.
     * Saved-method events are mirrored on the customer the connection maps them to (the payment method, or null).
     */
    public function handleGatewayWebhook(string $gatewayId, Request $request): ?Model
    {
        $gateway = str_starts_with($gatewayId, 'pgw_') ? PaymentGateway::withoutGlobalScopes()->find($gatewayId) : null;
        $account = $gateway ? Account::query()->find($gateway->account_id) : null;

        if (! $gateway || ! $account) {
            throw BillingException::missing('No such payment gateway.');
        }

        return $this->context->runAs($account, (bool) $gateway->livemode, function () use ($gateway, $request): ?Model {
            $gateway = PaymentGateway::query()->findOrFail($gateway->id);
            $target = $gateway->definition() ? $this->gateways->target($gateway) : null;

            if (! $target?->supports(GatewayCapability::Webhook)) {
                throw BillingException::missing('No such payment gateway.');
            }

            $result = $target->driver->verifyWebhook($request);

            if ($result?->method !== null) {
                $callbackId = $result->callbackId ?? hash('sha256', $request->getContent());

                return DB::transaction(fn () => $this->ledgerEntry($gateway->id, $callbackId, $gateway->account_id, (bool) $gateway->livemode)
                    ? $this->methods->mirror($gateway, $result->method)
                    : null);
            }

            if ($result === null || ($result->paymentId === null && $result->reference === null)) {
                return null;
            }

            $payment = Payment::query()
                ->where('payment_gateway_id', $gateway->id)
                ->when($result->paymentId, fn ($q, $id) => $q->where('id', $id), fn ($q) => $q->where('provider_reference', $result->reference))
                ->first();

            if (! $payment || ($result->reference && $payment->provider_reference && $payment->provider_reference !== $result->reference)) {
                return null;
            }

            $callbackId = $result->callbackId ?? hash('sha256', $request->getContent());

            return DB::transaction(function () use ($gateway, $callbackId, $payment, $result): Payment {
                if (! $this->ledger($gateway->id, $callbackId, $payment)) {
                    return $payment->refresh();
                }

                if ($result->refunds === []) {
                    return $this->apply($payment, $result);
                }

                $this->mirrorRefunds($payment, $result->refunds);

                return $payment->refresh();
            });
        });
    }

    /**
     * Refunds made at the gateway itself, recorded like any refund made elsewhere. A refund we issued is found by its
     * reference: a pending one moves to its final status, a succeeded one the gateway later reports failed or canceled
     * is reversed. Refunds count only for money the gateway holds (a succeeded payment, or an unkept mismatch in its
     * reported currency); a mismatch the driver refunded itself changes nothing; one of a payment still open is
     * answered 409 so the gateway resends it once the payment settled. One that cannot be recorded (amount beyond what
     * is refundable) is logged, as BillingException is not reported.
     *
     * @param  list<RefundNotice>  $notices
     */
    private function mirrorRefunds(Payment $payment, array $notices): void
    {
        $payment = Payment::query()->findOrFail($payment->id);

        if (in_array($payment->status, [PaymentStatus::Pending, PaymentStatus::RequiresAction], true)) {
            throw new BillingException('The payment of this refund is not settled yet; resend the event later.', status: 409, errorCode: 'payment_not_settled');
        }

        if (! $payment->isRefundable()) {
            return;
        }

        foreach ($notices as $notice) {
            if ($notice->currency !== $payment->collectedCurrency()) {
                continue;
            }

            try {
                $existing = Refund::query()->where('payment_id', $payment->id)->where('reference', $notice->reference)->first();

                // Recorded by hand under the gateway's refund id: from now on the gateway reports its outcome.
                $existing?->issued_via === Refund::VIA_RECORDED && $existing->update(['issued_via' => Refund::VIA_MIRRORED]);

                match (true) {
                    $existing === null => $this->refunds->record($payment, [
                        'reference' => $notice->reference,
                        'amount' => $notice->amount,
                        'status' => $notice->status->value,
                        'reason' => $notice->reason,
                        'issued_via' => Refund::VIA_MIRRORED,
                    ]),
                    $existing->status === RefundStatus::Pending && $notice->status !== RefundStatus::Pending => $this->refunds->transition($existing, $notice->status),
                    $existing->status === RefundStatus::Succeeded && ! $notice->status->holdsAmount() => $this->refunds->reverse($existing, $notice->status),
                    default => null,
                };
            } catch (BillingException $e) {
                Log::warning('Gateway refund not mirrored.', ['payment' => $payment->id, 'reference' => $notice->reference, 'amount' => $notice->amount, 'code' => $e->errorCode, 'message' => $e->getMessage()]);
            }
        }
    }

    /**
     * The customer is back from the gateway (/pay/return/{token}). The driver verifies server-to-server; a payment
     * that is already final is returned as is, so a reload or a second return never settles twice.
     */
    public function handleReturn(string $token, Request $request): Payment
    {
        $found = strlen($token) >= 40 ? Payment::withoutGlobalScopes()->where('return_token', $token)->first() : null;
        $account = $found ? Account::query()->find($found->account_id) : null;

        if (! $found || ! $account) {
            throw BillingException::missing('No such payment.');
        }

        return $this->context->runAs($account, (bool) $found->livemode, fn () => $this->serialized($found->id, function () use ($found, $request): Payment {
            $payment = Payment::query()->findOrFail($found->id);
            $target = $this->gateways->forStoredPayment($payment);

            // A payment superseded by a newer attempt may still have been paid at the gateway (another tab):
            // verify it while its invoice is open, so the money pays the invoice instead of being lost or reversed.
            $superseded = $payment->status === PaymentStatus::Canceled && Invoice::query()->find($payment->invoice_id)?->isOpen();

            if (($payment->status->isFinal() && ! $superseded) || ! $target?->supports(GatewayCapability::ReturnVerify)) {
                return $payment;
            }

            try {
                $this->remember($payment, $target->driver->returnDetails($payment, $request));
                $result = $target->driver->verifyReturn($payment, $request);
            } catch (BillingException $e) {
                throw $e;
            } catch (Throwable $e) {
                report($e);

                return $payment;
            }

            if (($result->paymentId && $result->paymentId !== $payment->id)
                || ($result->reference && $payment->provider_reference && $result->reference !== $payment->provider_reference)) {
                return $payment;
            }

            return $this->apply($payment, $result);
        }));
    }

    /**
     * One verification of a payment at a time. A second return (or a reconciliation) running beside the first would
     * ask the bank again after the first one settled, and a driver may then reverse or capture on its answer; waiting
     * here, it finds the payment final instead.
     *
     * @param  callable(): Payment  $verify
     */
    private function serialized(string $paymentId, callable $verify): Payment
    {
        try {
            return Cache::lock("payment-verify:{$paymentId}", 120)->block((int) config('billing.payments.verify_lock_wait', 15), $verify);
        } catch (LockTimeoutException) {
            return Payment::query()->findOrFail($paymentId);
        }
    }

    /**
     * Reconciliation (billing:payments:reconcile): asks the connection's driver for the outcome of a payment still
     * open on our side and settles it like a return. Only payments of an invoice that can still be paid are looked
     * up, so nothing is captured for an invoice that no longer needs the money, plus payments the merchant already
     * reported on their invoice under their own provider reference: that is this money, so it settles as the same
     * money (nothing paid twice, no requires_refund) instead of being abandoned. Driver exceptions propagate.
     */
    public function reconcile(Payment $found): Payment
    {
        $account = Account::query()->find($found->account_id);

        if (! $account || $found->payment_gateway_id === null) {
            return $found;
        }

        return $this->context->runAs($account, (bool) $found->livemode, fn () => $this->serialized($found->id, function () use ($found): Payment {
            $payment = Payment::query()->find($found->id);
            $invoice = $payment ? Invoice::query()->find($payment->invoice_id) : null;

            if (! $payment || ! in_array($payment->status, [PaymentStatus::RequiresAction, PaymentStatus::Pending], true)
                || ! (in_array($invoice?->status, [InvoiceStatus::Open, InvoiceStatus::Uncollectible], true) || ($payment->provider_reference !== null && $payment->reachedLedger()))) {
                return $payment ?? $found;
            }

            $target = $this->gateways->forStoredPayment($payment);

            if ($target?->gateway === null) {
                return $payment;
            }

            Payment::query()->whereKey($payment->id)->toBase()->update(['reconciled_at' => now()]);
            $result = $target->driver->lookupPayment($payment);

            if ($result === null
                || ($result->paymentId && $result->paymentId !== $payment->id)
                || ($result->reference && $payment->provider_reference && $result->reference !== $payment->provider_reference)) {
                return $payment;
            }

            return $this->apply($payment, $result);
        }));
    }

    /**
     * A connection payment still unresolved after the reconciliation cut-off: canceled (failure_code abandoned),
     * the invoice untouched. Money that still arrives for it revives it like any canceled payment.
     */
    public function abandon(Payment $found): Payment
    {
        $account = Account::query()->find($found->account_id);

        if (! $account) {
            return $found;
        }

        return $this->context->runAs($account, (bool) $found->livemode, function () use ($found): Payment {
            $payment = Payment::query()->find($found->id);

            if (! $payment || ! in_array($payment->status, [PaymentStatus::RequiresAction, PaymentStatus::Pending], true)) {
                return $payment ?? $found;
            }

            return $this->apply($payment, new PaymentResult(PaymentStatus::Canceled, failureCode: 'abandoned', failureMessage: 'The payment was not completed in time.'));
        });
    }

    /**
     * Issues a refund through the payment's own connection (capability `refunds`) and records it. The gateway call
     * runs under a per-payment lock so two requests cannot both refund the same remainder. An unkept mismatch is
     * refunded up to the amount the gateway reported, in its currency.
     *
     * @param  array{amount?: ?int, reason?: ?string, metadata?: ?array}  $data
     */
    public function refundAtGateway(Payment $payment, array $data): Refund
    {
        $target = $this->gateways->forStoredPayment($payment);

        if ($target?->gateway === null || ! $target->supports(GatewayCapability::Refunds)) {
            throw BillingException::invalid("This payment's gateway cannot issue refunds: pass the reference of the refund you issued.", 'reference');
        }

        return Cache::lock("payment-refund:{$payment->id}", 60)->block(15, function () use ($payment, $target, $data): Refund {
            $payment = Payment::query()->findOrFail($payment->id);

            if (! $payment->isRefundable()) {
                throw new BillingException('Only succeeded payments can be refunded.', errorCode: 'payment_not_refundable');
            }

            $refundable = $this->refunds->refundable($payment);
            $amount = $data['amount'] ?? $refundable;

            if ($amount < 1 || $amount > $refundable) {
                throw new BillingException('Refund amount must be between 1 and the refundable amount (:refundable).', param: 'amount', errorCode: 'amount_too_large', replace: ['refundable' => $refundable]);
            }

            // An earlier attempt for this amount ended without an answer and the gateway has since reported a refund of
            // that amount (mirrored from its webhook): that is the refund asked for, not a reason to issue another.
            $unanswered = "payment-refund-unanswered:{$payment->id}:{$amount}";

            if (($since = Cache::get($unanswered)) !== null) {
                $mirrored = Refund::query()->where('payment_id', $payment->id)->where('amount', $amount)
                    ->where('issued_via', Refund::VIA_MIRRORED)->whereIn('status', [RefundStatus::Pending, RefundStatus::Succeeded])
                    ->where('created_at', '>=', CarbonImmutable::createFromTimestamp((int) $since))->oldest('id')->first();

                if ($mirrored) {
                    Cache::forget($unanswered);

                    return $mirrored;
                }
            }

            try {
                $result = $target->driver->refund($payment, $amount, $data['reason'] ?? null);
            } catch (BillingException $e) {
                throw $e;
            } catch (Throwable $e) {
                report($e);
                $result = null;
            }

            // No refund id came back (a timeout, a 5xx): the gateway may still have created it.
            if ($result === null || blank($result->reference)) {
                Cache::add($unanswered, now()->getTimestamp(), now()->addDay());
            } else {
                Cache::forget($unanswered);
            }

            // A refund the gateway created but failed is kept, so the next attempt gets a new idempotency key.
            if ($result?->status === RefundStatus::Failed && filled($result->reference)) {
                $this->refunds->record($payment, ['reference' => $result->reference, 'amount' => $amount, 'status' => RefundStatus::Failed->value, 'reason' => $data['reason'] ?? null, 'issued_via' => Refund::VIA_GATEWAY]);
            }

            if ($result === null || $result->status === RefundStatus::Failed || blank($result->reference)) {
                throw new BillingException($result?->failureMessage ?? 'The payment gateway could not issue the refund.', errorCode: 'gateway_refund_failed');
            }

            return $this->refunds->record($payment, [
                'reference' => $result->reference,
                'amount' => $amount,
                'status' => $result->status->value,
                'reason' => $data['reason'] ?? null,
                'metadata' => $data['metadata'] ?? null,
                'issued_via' => Refund::VIA_GATEWAY,
            ]);
        });
    }

    /** @param  array<string, scalar>  $details */
    private function remember(Payment $payment, array $details): void
    {
        if ($details !== []) {
            $payment->update(['provider_details' => array_merge($payment->provider_details ?? [], $details)]);
        }
    }

    /** Replay ledger row; false when this callback was processed before. Runs inside the caller's transaction. */
    private function ledger(string $provider, string $callbackId, Payment $payment): bool
    {
        return $this->ledgerEntry($provider, $callbackId, $payment->account_id, (bool) $payment->livemode, $payment->id);
    }

    private function ledgerEntry(string $provider, string $callbackId, string $accountId, bool $livemode, ?string $paymentId = null): bool
    {
        try {
            DB::transaction(fn () => ProviderCallback::create([
                'provider' => $provider,
                'callback_id' => $callbackId,
                'account_id' => $accountId,
                'livemode' => $livemode,
                'payment_id' => $paymentId,
            ]));
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    /**
     * Idempotent: once a payment reached a final status, later results for it are ignored
     * (except money arriving for a payment that was canceled meanwhile).
     */
    private function apply(Payment $payment, PaymentResult $result, bool $countAttempt = true): Payment
    {
        return DB::transaction(function () use ($payment, $result, $countAttempt): Payment {
            // Subscription, invoice, then payment: the order the engine, dunning and recordPayment use.
            $subscriptionId = Invoice::query()->whereKey($payment->invoice_id)->value('subscription_id');

            if ($subscriptionId) {
                Subscription::query()->lockForUpdate()->find($subscriptionId);
            }

            $invoice = Invoice::query()->lockForUpdate()->findOrFail($payment->invoice_id);
            $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            $revived = $payment->status === PaymentStatus::Canceled && $result->status === PaymentStatus::Succeeded;

            if ($payment->status->isFinal() && ! $revived) {
                return $payment;
            }

            if ($result->gatewayCustomer !== null && $payment->payment_gateway_id !== null && in_array($result->status, [PaymentStatus::RequiresAction, PaymentStatus::Succeeded], true)) {
                $this->gatewayCustomers->remember($payment->payment_gateway_id, $payment->customer_id, $result->gatewayCustomer);
            }

            // A charge the provider accepted but has not settled: remember its reference so the callback can find it.
            if ($result->status === PaymentStatus::Pending) {
                $result->reference && $payment->provider_reference === null && $payment->update(['provider_reference' => $result->reference]);

                return $payment;
            }

            if ($result->status === PaymentStatus::Failed && str_ends_with((string) $result->failureCode, '_not_reversed')) {
                return $this->holdUnreversed($payment, $result);
            }

            if ($result->status === PaymentStatus::Succeeded && $this->amountMismatch($payment, $result)) {
                // Platform callbacks are reports their sender can correct and resend: refused, nothing stored.
                if ($payment->payment_gateway_id === null) {
                    throw new BillingException('The reported amount does not match the payment.', errorCode: 'amount_mismatch');
                }

                return $this->refuseMismatch($payment, $result);
            }

            $changed = $payment->status !== $result->status;
            $redirect = $result->redirect;

            $payment->update([
                'status' => $result->status,
                'provider_reference' => $result->reference ?? $payment->provider_reference,
                'redirect' => $redirect ? $redirect->toArray() : $payment->redirect,
                'redirect_url' => match (true) {
                    $redirect === null => $payment->redirect_url,
                    $redirect->isPost() => URL::signedRoute('payments.redirect', ['payment' => $payment->id]),
                    default => $redirect->url,
                },
                'failure_code' => $result->failureCode,
                'failure_message' => $result->failureMessage,
                'provider_details' => $result->details ? array_merge($payment->provider_details ?? [], $result->details) : $payment->provider_details,
            ]);

            if ($changed && $result->status !== PaymentStatus::Canceled) {
                $this->events->record("payment.{$result->status->value}", $payment);

                if ($result->status === PaymentStatus::RequiresAction && $payment->invoice) {
                    $this->events->record('invoice.payment_action_required', $payment->invoice);
                }
            }

            if ($result->status === PaymentStatus::Succeeded) {
                if ($result->paymentMethod) {
                    $this->methods->attachFromCallback($payment, $result->paymentMethod, $payment->provider);
                }

                if (in_array($invoice->status, [InvoiceStatus::Open, InvoiceStatus::Uncollectible], true)) {
                    $this->invoices->markPaid($invoice, $payment);
                    $this->flagOverCollection($invoice, $payment);
                } elseif (! $payment->reachedLedger()) {
                    // Money arrived for an invoice that is already paid or void: needs a refund by a human. Not when the
                    // merchant already reported this very payment (its provider reference) on the invoice, as markPaid matches.
                    $payment->update(['requires_refund_at' => now()]);
                    $this->events->record('payment.requires_refund', $payment);
                } else {
                    $this->flagOverCollection($invoice, $payment);
                }
            } elseif ($result->status === PaymentStatus::Failed && $countAttempt && $invoice->isOpen()) {
                $invoice->update([
                    'attempted' => true,
                    'last_payment_error' => array_filter(['code' => $result->failureCode ?? 'payment_failed', 'message' => $result->failureMessage], fn ($v) => $v !== null),
                ]);
                $this->dunning->paymentFailed($invoice);
            }

            return $payment;
        });
    }

    /**
     * The merchant reported this payment's money on the invoice under its provider reference, but for less than the
     * gateway collected: the same money, yet the difference reached no invoice, so it is flagged for a refund
     * (provider_details.over_collected_amount, payment.requires_refund). A report that settled the invoice with more
     * than was due credited the rest to the customer balance, which counts as reported.
     */
    private function flagOverCollection(Invoice $invoice, Payment $payment): void
    {
        $reference = $payment->provider_reference ?? $payment->id;
        $report = InvoicePayment::query()->where('invoice_id', $invoice->id)->where('reference', $reference)->whereNull('payment_id')->first();

        if ($report === null) {
            return;
        }

        $credited = $invoice->status === InvoiceStatus::Paid && $invoice->last_payment_reference === $reference
            ? -(int) CustomerBalanceTransaction::query()->where('invoice_id', $invoice->id)->where('type', 'invoice_overpaid')->sum('amount')
            : 0;
        $over = $payment->amount - $report->amount - $credited;

        if ($over < 1) {
            return;
        }

        $payment->update([
            'provider_details' => array_merge($payment->provider_details ?? [], ['over_collected_amount' => $over]),
            'requires_refund_at' => now(),
        ]);
        $this->events->record('payment.requires_refund', $payment);
    }

    /**
     * A connection reported collecting another amount (or none) and its driver did not refund it: the attempt fails,
     * the invoice is left as it is (no dunning attempt) and payment.requires_refund asks a human to refund it.
     */
    private function refuseMismatch(Payment $payment, PaymentResult $result): Payment
    {
        $payment->update([
            'status' => PaymentStatus::Failed,
            'provider_reference' => $result->reference ?? $payment->provider_reference,
            'failure_code' => 'amount_mismatch',
            'failure_message' => 'The gateway reported another amount than the payment and nothing was refunded: refund it at the gateway.',
            'provider_details' => array_merge($payment->provider_details ?? [], ['reported_amount' => $result->amount, 'reported_currency' => $result->currency]),
            'requires_refund_at' => now(),
        ]);

        $this->events->record('payment.failed', $payment);
        $this->events->record('payment.requires_refund', $payment);

        return $payment;
    }

    /**
     * The bank confirmed the money, the driver refused it (another amount, a failed settle) and the bank then refused
     * the reversal: the money is still there. Not a decline, so no dunning attempt; a human refunds it at the bank.
     */
    private function holdUnreversed(Payment $payment, PaymentResult $result): Payment
    {
        $payment->update([
            'status' => PaymentStatus::Failed,
            'provider_reference' => $result->reference ?? $payment->provider_reference,
            'failure_code' => $result->failureCode,
            'failure_message' => $result->failureMessage,
            'provider_details' => $result->details ? array_merge($payment->provider_details ?? [], $result->details) : $payment->provider_details,
            'requires_refund_at' => now(),
        ]);

        $this->events->record('payment.failed', $payment);
        $this->events->record('payment.requires_refund', $payment);

        return $payment;
    }

    /** Connection drivers must report what they collected; the legacy platform callbacks may leave it out. */
    private function amountMismatch(Payment $payment, PaymentResult $result): bool
    {
        if ($payment->payment_gateway_id !== null && ($result->amount === null || $result->currency === null)) {
            return true;
        }

        return ($result->amount !== null && $result->amount !== $payment->amount)
            || ($result->currency !== null && strtolower($result->currency) !== $payment->currency);
    }

    /**
     * Run the driver call with no transaction or lock of ours open; a driver crash becomes a failed attempt.
     *
     * @param  callable(): PaymentResult  $call
     */
    private function settle(Payment $payment, callable $call, bool $countAttempt = true): Payment
    {
        try {
            $result = $call();
        } catch (Throwable $e) {
            report($e);
            $result = PaymentResult::failed('provider_error', 'The payment provider could not process the request.');
        }

        if ($result->redirect && ! $result->redirect->isSafe()) {
            $result = PaymentResult::failed('provider_error', 'Payment service returned an unsafe redirect URL.');
        }

        // Unscoped: the (provider, provider_reference) unique index spans every account and mode.
        $reused = $result->reference && Payment::withoutGlobalScopes()
            ->where('provider', $payment->provider)
            ->where('provider_reference', $result->reference)
            ->whereKeyNot($payment->id)
            ->exists();

        return $this->apply($payment, $reused ? PaymentResult::failed('duplicate_reference', 'The provider reused a payment reference.') : $result, $countAttempt);
    }

    /** @return Builder<Payment> payments the provider accepted (it returned a reference) but has not settled */
    private function charges(string $invoiceId): Builder
    {
        return Payment::query()->where('invoice_id', $invoiceId)->where('status', PaymentStatus::Pending)->whereNotNull('provider_reference');
    }

    private function inFlightCharge(string $invoiceId): ?Payment
    {
        return $this->charges($invoiceId)->where('created_at', '>', now()->subHours(self::STALE_CHARGE_HOURS))->latest('id')->first();
    }

    /**
     * Short transaction: lock the invoice, make sure it can still be paid, and record the attempt.
     */
    private function reserve(Invoice $invoice, GatewayTarget $target, bool $reuse, ?PaymentMethod $method = null, ?string $returnUrl = null): Payment
    {
        return DB::transaction(function () use ($invoice, $target, $reuse, $method, $returnUrl): Payment {
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if (! $invoice->isOpen() || $invoice->amount_remaining <= 0) {
                throw BillingException::state('Only open invoices with an amount remaining can be paid.');
            }

            if ($reuse) {
                // A charge the provider accepted but has not settled yet would be paid twice.
                if ($this->inFlightCharge($invoice->id)) {
                    throw BillingException::state('A payment for this invoice is still being processed by the provider.');
                }

                $active = Payment::query()
                    ->where('invoice_id', $invoice->id)
                    ->whereIn('status', [PaymentStatus::Pending, PaymentStatus::RequiresAction])
                    ->orderByDesc('id')
                    ->first();

                if ($active) {
                    $reusable = $active->status === PaymentStatus::RequiresAction && $active->redirect_url
                        && $active->provider === $target->provider() && $active->payment_gateway_id === $target->gatewayId()
                        && $active->amount === $invoice->amount_remaining;

                    if ($reusable) {
                        return $active;
                    }

                    if ($active->status === PaymentStatus::Pending && $active->created_at->gt(now()->subMinutes(self::STALE_PENDING_MINUTES))) {
                        throw BillingException::state('A payment for this invoice is already being created.');
                    }

                    $active->update(['status' => PaymentStatus::Canceled]);
                }
            }

            return Payment::create([
                'invoice_id' => $invoice->id,
                'customer_id' => $invoice->customer_id,
                'payment_method_id' => $method?->id,
                'provider' => $target->provider(),
                'payment_gateway_id' => $target->gatewayId(),
                'return_token' => $reuse && $target->supports(GatewayCapability::ReturnVerify) ? Str::random(48) : null,
                'return_url' => $returnUrl,
                'amount' => $invoice->amount_remaining,
                'currency' => $invoice->currency,
                'status' => PaymentStatus::Pending,
            ]);
        });
    }
}
