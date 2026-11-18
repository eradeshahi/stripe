<?php

namespace App\Billing\Services;

use App\Billing\Enums\CollectionMethod;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Payments\RefundStatus;
use App\Billing\Support\BillingContext;
use App\Billing\Support\LocalDate;
use App\Billing\Support\Locale;
use App\Billing\Support\Money;
use App\Mail\CustomerNotificationMail;
use App\Models\Account;
use App\Models\BillingSettings;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Refund;
use App\Models\Subscription;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Turns domain events, and the reminders CustomerReminders schedules, into customer emails. Everything runs inside
 * the account + mode they belong to, so the customer, invoice and settings can only ever be that tenant's. One email
 * per event id; per refund, renewal period or card expiry for the others.
 */
class CustomerNotifier
{
    /** @var list<string> */
    public const TYPES = [
        'invoice.finalized', 'invoice.sent', 'invoice.paid', 'invoice.payment_requested', 'invoice.payment_failed',
        'credit_note.created',
        'customer.subscription.trial_will_end', 'customer.subscription.deleted',
        'refund.created', 'refund.updated',
    ];

    /** Event types whose toggle is stored under another key. */
    private const TOGGLES = ['refund.created' => 'refund.succeeded', 'refund.updated' => 'refund.succeeded'];

    public function __construct(private readonly BillingContext $context) {}

    /** The customer_notifications key of an email that is not one per event. */
    public static function dedupeKey(string ...$parts): string
    {
        return 'ntf_'.substr(hash('sha256', implode(':', $parts)), 0, 32);
    }

    public static function sent(string $key): bool
    {
        return DB::table('customer_notifications')->where('event_id', $key)->exists();
    }

    /**
     * A reminder CustomerReminders scheduled; $data was captured when it fell due, so a test clock's frozen time
     * does not matter here.
     *
     * @param  array<string, mixed>  $data
     */
    public function remind(string $type, string $accountId, bool $livemode, string $objectId, string $key, array $data): void
    {
        $account = Account::query()->find($accountId);

        if (! $account) {
            return;
        }

        $this->context->runAs($account, $livemode, function () use ($type, $account, $livemode, $objectId, $key, $data): void {
            if ((BillingSettings::current()->customerEmails()[$type] ?? false) !== true) {
                return;
            }

            $mail = match ($type) {
                'invoice.upcoming' => $this->renewalMail($objectId, $account, $data),
                'payment_method.card_expiring' => $this->cardExpiringMail($objectId, $account, $data),
                default => null,
            };

            $mail && $this->deliver($key, $type, $mail[0], $account, $livemode, $mail[1]);
        });
    }

    public function handle(string $eventId): void
    {
        $event = Event::withoutGlobalScopes()->find($eventId);
        $account = $event ? Account::query()->find($event->account_id) : null;

        if (! $event || ! $account || ! in_array($event->type, self::TYPES, true)) {
            return;
        }

        $this->context->runAs($account, (bool) $event->livemode, fn () => $this->notify($event, $account));
    }

    private function notify(Event $event, Account $account): void
    {
        $settings = BillingSettings::current();

        if (($settings->customerEmails()[self::TOGGLES[$event->type] ?? $event->type] ?? true) === false) {
            return;
        }

        $mail = match (true) {
            $event->type === 'invoice.paid' => $this->receiptMail($event, $account),
            $event->type === 'credit_note.created' => $this->creditNoteMail($event, $account),
            str_starts_with($event->type, 'refund.') => $this->refundMail($event, $account),
            str_starts_with($event->type, 'invoice.') => $this->invoiceMail($event, $account, $settings),
            default => $this->subscriptionMail($event, $account),
        };

        if (! $mail) {
            return;
        }

        $this->deliver($mail[2] ?? $event->id, $event->type, $mail[0], $account, (bool) $event->livemode, $mail[1]);
    }

    /** @param  Closure(): CustomerNotificationMail  $build */
    private function deliver(string $key, string $type, Customer $customer, Account $account, bool $livemode, Closure $build): void
    {
        $locale = Locale::forCustomer($customer, $account);

        // Test mode is a sandbox: like Stripe, it only emails the account's own team, never a real customer.
        $suppressed = ! $livemode && ! config('billing.sandbox.email_customers') && ! $this->isTeamAddress($account, (string) $customer->email);

        $claimed = DB::table('customer_notifications')->insertOrIgnore([
            'event_id' => $key,
            'account_id' => $account->id,
            'livemode' => $livemode,
            'type' => $type,
            'customer_id' => $customer->id,
            'recipient' => $customer->email,
            'suppressed' => $suppressed,
            'created_at' => now(),
        ]);

        if (! $claimed || $suppressed) {
            return;
        }

        try {
            Locale::run($locale, fn () => Mail::to($customer->email)->locale($locale)->send($build()));
        } catch (Throwable $e) {
            DB::table('customer_notifications')->where('event_id', $key)->delete();

            throw $e;
        }
    }

    private function isTeamAddress(Account $account, string $email): bool
    {
        return User::query()
            ->where(fn ($q) => $q->where('account_id', $account->id)->orWhereIn('id', DB::table('account_user')->where('account_id', $account->id)->select('user_id')))
            ->whereRaw('lower(email) = ?', [strtolower($email)])
            ->exists();
    }

    /** @return array{0: Customer, 1: Closure(): CustomerNotificationMail}|null */
    private function invoiceMail(Event $event, Account $account, BillingSettings $settings): ?array
    {
        $invoice = Invoice::query()->find($event->object_id);

        if (! $invoice || ! $invoice->isOpen() || ! $invoice->hosted_token || $invoice->amount_remaining <= 0) {
            return null;
        }

        // A paused subscription is frozen: its customer is not asked to pay until it resumes.
        if ($invoice->collection_paused_at || $invoice->subscription?->status === SubscriptionStatus::Paused) {
            return null;
        }

        if ($event->type === 'invoice.payment_requested' && ! $this->wantsPaymentRequest($event, $invoice, $settings)) {
            return null;
        }

        $customer = $this->recipient($invoice->customer_id);

        if (! $customer) {
            return null;
        }

        // The email asks the customer to pay at the hosted link, so it must work for the link's full lifetime from now.
        $invoice->update(['hosted_link_renewed_at' => now()]);

        $failure = $invoice->last_payment_error['message'] ?? null;
        $slug = str_replace(['.', '_'], '-', $event->type);
        $number = ['number' => $invoice->number];

        return [$customer, fn () => new CustomerNotificationMail(
            $slug,
            match ($slug) {
                'invoice-payment-requested' => __('Payment due for invoice :number', $number),
                'invoice-payment-failed' => __('Payment failed for invoice :number', $number),
                default => __('Invoice :number from :name', $number + ['name' => $account->name]),
            },
            $account->name,
            $account->email,
            [
                'name' => $customer->name ?: $customer->email,
                'number' => $invoice->number,
                'amount' => Money::format($invoice->amount_remaining, $invoice->currency),
                'dueDate' => LocalDate::date($invoice->due_date),
                'hostedUrl' => $invoice->hostedUrl(),
                'pdfUrl' => $invoice->pdfUrl(),
                'reason' => $failure,
            ],
        )];
    }

    /** @return array{0: Customer, 1: Closure(): CustomerNotificationMail}|null */
    private function receiptMail(Event $event, Account $account): ?array
    {
        $invoice = Invoice::query()->find($event->object_id);
        $customer = $invoice && $invoice->status === InvoiceStatus::Paid && $invoice->amount_paid > 0 && $invoice->hosted_token
            ? $this->recipient($invoice->customer_id)
            : null;

        if (! $customer) {
            return null;
        }

        return [$customer, fn () => new CustomerNotificationMail('invoice-paid', __('Receipt for invoice :number', ['number' => $invoice->number]), $account->name, $account->email, [
            'name' => $customer->name ?: $customer->email,
            'number' => $invoice->number,
            'amount' => Money::format($invoice->amount_paid, $invoice->currency),
            'paidAt' => LocalDate::date($invoice->paid_at ?? now()),
            'hostedUrl' => $invoice->hostedUrl(),
            'pdfUrl' => $invoice->pdfUrl(),
        ])];
    }

    /** @return array{0: Customer, 1: Closure(): CustomerNotificationMail}|null */
    private function creditNoteMail(Event $event, Account $account): ?array
    {
        $note = CreditNote::query()->find($event->object_id);
        $customer = $note && $note->email_type !== 'none' && $note->status === 'issued' && $note->hosted_token
            ? $this->recipient($note->customer_id)
            : null;

        if (! $customer) {
            return null;
        }

        return [$customer, fn () => new CustomerNotificationMail('credit-note-created', __('Credit note :number from :name', ['number' => $note->number, 'name' => $account->name]), $account->name, $account->email, [
            'name' => $customer->name ?: $customer->email,
            'number' => $note->number,
            'invoiceNumber' => $note->invoice?->number,
            'amount' => Money::format($note->total, $note->currency),
            'memo' => $note->memo,
            'hostedUrl' => $note->hostedUrl(),
            'pdfUrl' => $note->pdfUrl(),
        ])];
    }

    /**
     * Only a refund that succeeded: recorded as succeeded, or a pending one that settled. Once per refund.
     *
     * @return array{0: Customer, 1: Closure(): CustomerNotificationMail, 2: string}|null
     */
    private function refundMail(Event $event, Account $account): ?array
    {
        $refund = Refund::query()->find($event->object_id);
        $customer = $refund && $refund->status === RefundStatus::Succeeded && ($event->data['status'] ?? null) === RefundStatus::Succeeded->value
            ? $this->recipient($refund->customer_id)
            : null;

        if (! $customer) {
            return null;
        }

        $invoice = Invoice::query()->find($refund->invoice_id);
        $payment = Payment::query()->find($refund->payment_id);

        return [$customer, fn () => new CustomerNotificationMail('refund-succeeded', __('Refund from :name', ['name' => $account->name]), $account->name, $account->email, [
            'name' => $customer->name ?: $customer->email,
            'amount' => Money::format($refund->amount, $refund->currency),
            'refundedAt' => LocalDate::date($event->created_at ?? now()),
            'paid' => $payment ? Money::format($payment->amount, $payment->currency) : null,
            'number' => $invoice?->number,
            'hostedUrl' => $invoice?->hosted_token ? $invoice->hostedUrl() : null,
        ]), self::dedupeKey('refund.succeeded', $refund->id)];
    }

    /**
     * @param  array<string, mixed>  $data  amount, currency and renews_at of the renewal it announces
     * @return array{0: Customer, 1: Closure(): CustomerNotificationMail}|null
     */
    private function renewalMail(string $subscriptionId, Account $account, array $data): ?array
    {
        $subscription = Subscription::query()->with('items.price.product')->find($subscriptionId);

        // Not matched against the current period: a test clock replay may already have renewed it when the job runs.
        if (! $subscription || ! CustomerReminders::renews($subscription)) {
            return null;
        }

        $customer = $this->recipient($subscription->customer_id);

        if (! $customer) {
            return null;
        }

        return [$customer, fn () => new CustomerNotificationMail('subscription-renewal-reminder', __('Your subscription renews on :date', ['date' => LocalDate::date((int) $data['renews_at'])]), $account->name, $account->email, [
            'name' => $customer->name ?: $customer->email,
            'amount' => Money::format((int) $data['amount'], (string) $data['currency']),
            'renewsAt' => LocalDate::date((int) $data['renews_at']),
            'items' => $subscription->items->map(fn ($item) => [
                'name' => $item->price?->product?->name ?? $item->price_id,
                'quantity' => $item->quantity > 1 ? Locale::digits($item->quantity) : null,
            ])->all(),
            'portalUrl' => app(PortalSessionService::class)->emailLink($customer),
        ])];
    }

    /**
     * @param  array<string, mixed>  $data  the exp_month and exp_year the reminder is about
     * @return array{0: Customer, 1: Closure(): CustomerNotificationMail}|null
     */
    private function cardExpiringMail(string $methodId, Account $account, array $data): ?array
    {
        $method = PaymentMethod::query()->find($methodId);
        $card = $method?->card ?? [];

        if (! $method || $method->type !== 'card' || $method->detached_at
            || (int) ($card['exp_month'] ?? 0) !== (int) $data['exp_month'] || (int) ($card['exp_year'] ?? 0) !== (int) $data['exp_year']) {
            return null;
        }

        $customer = $this->recipient($method->customer_id);

        if (! $customer) {
            return null;
        }

        return [$customer, fn () => new CustomerNotificationMail('card-expiring', __('Your card is expiring soon'), $account->name, $account->email, [
            'name' => $customer->name ?: $customer->email,
            'brand' => ucfirst((string) ($card['brand'] ?? 'card')),
            'last4' => Locale::digits((string) ($card['last4'] ?? '')),
            'expiry' => Locale::digits(sprintf('%02d/%d', $card['exp_month'], $card['exp_year'])),
            'portalUrl' => app(PortalSessionService::class)->emailLink($customer),
        ])];
    }

    /**
     * Merchant-collected invoices are charged by the merchant's system, so reminding the customer is opt-in
     * (toggle null = only invoices sent to the customer, true = all invoices).
     * Repeated requests inside the grace window are not mailed; the first and every dunning request are.
     */
    private function wantsPaymentRequest(Event $event, Invoice $invoice, BillingSettings $settings): bool
    {
        $request = $event->data['payment_request'] ?? [];

        $phase = $request['phase'] ?? null;
        // An incomplete subscription's first invoice reports phase "incomplete" in both its grace and dunning stages.
        $dunning = $invoice->dunning_started_at !== null && $invoice->dunning_started_at->getTimestamp() <= (int) ($request['requested_at'] ?? 0);
        $graceRequest = $phase === 'grace' || ($phase === 'incomplete' && ! $dunning);

        if ($graceRequest && (int) ($request['attempt'] ?? 1) > 1) {
            return false;
        }

        return $invoice->collection_method === CollectionMethod::SendInvoice
            || $settings->customerEmails()['invoice.payment_requested'] === true;
    }

    /** @return array{0: Customer, 1: Closure(): CustomerNotificationMail}|null */
    private function subscriptionMail(Event $event, Account $account): ?array
    {
        $subscription = Subscription::query()->find($event->object_id);

        if (! $subscription) {
            return null;
        }

        $trial = $event->type === 'customer.subscription.trial_will_end';

        if ($trial && ($subscription->status !== SubscriptionStatus::Trialing || ! $subscription->trial_end)) {
            return null;
        }

        if (! $trial && $subscription->status !== SubscriptionStatus::Canceled) {
            return null;
        }

        $customer = $this->recipient($subscription->customer_id);

        if (! $customer) {
            return null;
        }

        $data = ['name' => $customer->name ?: $customer->email];

        return [$customer, fn () => $trial
            ? new CustomerNotificationMail('trial-will-end', __('Your trial ends soon'), $account->name, $account->email,
                $data + ['trialEnd' => LocalDate::date($subscription->trial_end)])
            : new CustomerNotificationMail('subscription-canceled', __('Your subscription was canceled'), $account->name, $account->email,
                $data + ['canceledAt' => LocalDate::date($subscription->canceled_at)])];
    }

    private function recipient(?string $customerId): ?Customer
    {
        $customer = $customerId ? Customer::query()->find($customerId) : null;

        return $customer && filter_var($customer->email, FILTER_VALIDATE_EMAIL) ? $customer : null;
    }
}
