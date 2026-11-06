<?php

namespace App\Billing\Services;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\PaymentStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Payments\PaymentManager;
use App\Billing\Payments\PaymentResult;
use App\Billing\Support\BillingContext;
use App\Models\Account;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\ProviderCallback;
use App\Models\Subscription;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class PaymentService
{
    /** A payment row that never got a provider answer is considered abandoned after this many minutes. */
    private const STALE_PENDING_MINUTES = 5;

    /** An off-session charge the provider accepted but never settled is retried after this many hours. */
    private const STALE_CHARGE_HOURS = 72;

    public function __construct(
        private readonly PaymentManager $providers,
        private readonly InvoiceService $invoices,
        private readonly DunningService $dunning,
        private readonly EventRecorder $events,
        private readonly BillingContext $context,
        private readonly PaymentMethodService $methods,
    ) {}

    /**
     * Customer-present payment: returns the payment with a redirect_url to send the customer to.
     * Calling it again for the same open invoice returns the still-valid payment instead of a second gateway session.
     * Must be called outside a database transaction: the provider HTTP call runs between two short ones.
     *
     * @param  array{return_url?: string}  $options
     */
    public function start(Invoice $invoice, ?string $provider = null, array $options = []): Payment
    {
        $provider ??= $this->providers->getDefaultDriver();
        $payment = $this->reserve($invoice, $provider, reuse: true);

        if ($payment->status !== PaymentStatus::Pending) {
            return $payment;
        }

        return $this->settle($payment, fn () => $this->providers->driver($provider, (bool) $payment->livemode)->createPayment($payment, $invoice, $options), countAttempt: false);
    }

    /**
     * Customer-absent payment for charge_automatically invoices (renewals and dunning retries), charging the
     * subscription's default payment method, else the customer's. A charge the provider still has in flight is
     * not repeated: its callback settles it.
     */
    public function collectOffSession(Invoice $invoice): Payment
    {
        if ($inFlight = $this->inFlightCharge($invoice->id)) {
            return $inFlight;
        }

        // Given up on: canceled, so money that still arrives for it pays the invoice or is flagged for a refund.
        $this->charges($invoice->id)->update(['status' => PaymentStatus::Canceled]);

        $provider = $this->providers->getDefaultDriver();
        $method = $this->methods->forInvoice($invoice);
        $payment = $this->reserve($invoice, $provider, reuse: false, method: $method);

        return $this->settle($payment, fn () => $this->providers->driver($provider, (bool) $payment->livemode)->chargeOffSession($payment, $invoice, $method));
    }

    /**
     * Inbound provider callback. Order matters: authenticate, decode, find the payment (unscoped, the only place
     * that is allowed to), then do everything else inside that payment's own account and mode.
     */
    public function handleWebhook(string $provider, Request $request): Payment
    {
        if (! in_array($provider, $this->providers->available(), true)) {
            throw BillingException::missing("Unknown payment provider '{$provider}'.");
        }

        // The callback must be signed with the secret of the mode its payment belongs to.
        $driver = null;
        $trustedModes = [];
        $failure = null;

        foreach ([true, false] as $mode) {
            $candidate = $this->providers->driver($provider, $mode);

            try {
                $this->providers->guard()->assertTrusted($request, $candidate);
                $trustedModes[] = $mode;
                $driver ??= $candidate;
            } catch (BillingException $e) {
                $failure ??= $e;
            }
        }

        if ($driver === null) {
            throw $failure;
        }

        $result = $driver->parseWebhook($request);

        $found = Payment::withoutGlobalScopes()
            ->where('provider', $provider)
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

        return $this->context->runAs($account, (bool) $found->livemode, function () use ($provider, $result, $found, $callbackId): Payment {
            return DB::transaction(function () use ($provider, $result, $found, $callbackId): Payment {
                try {
                    ProviderCallback::create([
                        'provider' => $provider,
                        'callback_id' => $callbackId,
                        'account_id' => $found->account_id,
                        'livemode' => $found->livemode,
                        'payment_id' => $found->id,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    throw new BillingException('This callback was already processed.', status: 409, errorCode: 'callback_replayed');
                }

                return $this->apply(Payment::query()->findOrFail($found->id), $result);
            });
        });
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

            // A charge the provider accepted but has not settled: remember its reference so the callback can find it.
            if ($result->status === PaymentStatus::Pending) {
                $result->reference && $payment->provider_reference === null && $payment->update(['provider_reference' => $result->reference]);

                return $payment;
            }

            if ($result->status === PaymentStatus::Succeeded && $this->amountMismatch($payment, $result)) {
                throw new BillingException('The reported amount does not match the payment.', errorCode: 'amount_mismatch');
            }

            $changed = $payment->status !== $result->status;

            $payment->update([
                'status' => $result->status,
                'provider_reference' => $result->reference ?? $payment->provider_reference,
                'redirect_url' => $result->redirectUrl ?? $payment->redirect_url,
                'failure_code' => $result->failureCode,
                'failure_message' => $result->failureMessage,
            ]);

            if ($changed && $result->status !== PaymentStatus::Canceled) {
                $this->events->record("payment.{$result->status->value}", $payment);
            }

            if ($result->status === PaymentStatus::Succeeded) {
                if ($result->paymentMethod) {
                    $this->methods->attachFromCallback($payment, $result->paymentMethod, $payment->provider);
                }

                if (in_array($invoice->status, [InvoiceStatus::Open, InvoiceStatus::Uncollectible], true)) {
                    $this->invoices->markPaid($invoice, $payment);
                } else {
                    // Money arrived for an invoice that is already paid or void: needs a refund by a human.
                    $this->events->record('payment.requires_refund', $payment);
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

    private function amountMismatch(Payment $payment, PaymentResult $result): bool
    {
        return ($result->amount !== null && $result->amount !== $payment->amount)
            || ($result->currency !== null && strtolower($result->currency) !== $payment->currency);
    }

    /**
     * Run the provider call with no transaction or lock of ours open; a provider crash becomes a failed attempt.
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
    private function reserve(Invoice $invoice, string $provider, bool $reuse, ?PaymentMethod $method = null): Payment
    {
        return DB::transaction(function () use ($invoice, $provider, $reuse, $method): Payment {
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
                        && $active->provider === $provider && $active->amount === $invoice->amount_remaining;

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
                'provider' => $provider,
                'amount' => $invoice->amount_remaining,
                'currency' => $invoice->currency,
                'status' => PaymentStatus::Pending,
            ]);
        });
    }
}
