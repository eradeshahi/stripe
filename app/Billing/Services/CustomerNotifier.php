<?php

namespace App\Billing\Services;

use App\Billing\Enums\CollectionMethod;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Support\BillingContext;
use App\Billing\Support\Money;
use App\Mail\CustomerNotificationMail;
use App\Models\Account;
use App\Models\BillingSettings;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Subscription;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Turns domain events into customer emails. Everything runs inside the event's own account + mode, so the
 * customer, invoice and settings can only ever be that tenant's; one email per event id.
 */
class CustomerNotifier
{
    /** @var list<string> */
    public const TYPES = [
        'invoice.finalized', 'invoice.sent', 'invoice.paid', 'invoice.payment_requested', 'invoice.payment_failed',
        'credit_note.created',
        'customer.subscription.trial_will_end', 'customer.subscription.deleted',
    ];

    public function __construct(private readonly BillingContext $context) {}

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

        if (($settings->customerEmails()[$event->type] ?? true) === false) {
            return;
        }

        $mail = match (true) {
            $event->type === 'invoice.paid' => $this->receiptMail($event, $account),
            $event->type === 'credit_note.created' => $this->creditNoteMail($event, $account),
            str_starts_with($event->type, 'invoice.') => $this->invoiceMail($event, $account, $settings),
            default => $this->subscriptionMail($event, $account),
        };

        if (! $mail) {
            return;
        }

        [$customer, $message] = $mail;

        $claimed = DB::table('customer_notifications')->insertOrIgnore([
            'event_id' => $event->id,
            'account_id' => $event->account_id,
            'livemode' => (bool) $event->livemode,
            'type' => $event->type,
            'customer_id' => $customer->id,
            'recipient' => $customer->email,
            'created_at' => now(),
        ]);

        if (! $claimed) {
            return;
        }

        try {
            Mail::to($customer->email)->send($message);
        } catch (Throwable $e) {
            DB::table('customer_notifications')->where('event_id', $event->id)->delete();

            throw $e;
        }
    }

    /** @return array{0: Customer, 1: CustomerNotificationMail}|null */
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
        $subjects = [
            'invoice-finalized' => "Invoice {$invoice->number} from {$account->name}",
            'invoice-sent' => "Invoice {$invoice->number} from {$account->name}",
            'invoice-payment-requested' => "Payment due for invoice {$invoice->number}",
            'invoice-payment-failed' => "Payment failed for invoice {$invoice->number}",
        ];

        return [$customer, new CustomerNotificationMail($slug, $subjects[$slug], $account->name, $account->email, [
            'name' => $customer->name ?: $customer->email,
            'number' => $invoice->number,
            'amount' => Money::format($invoice->amount_remaining, $invoice->currency),
            'dueDate' => $invoice->due_date?->toFormattedDateString(),
            'hostedUrl' => $invoice->hostedUrl(),
            'pdfUrl' => $invoice->pdfUrl(),
            'reason' => $failure,
        ])];
    }

    /** @return array{0: Customer, 1: CustomerNotificationMail}|null */
    private function receiptMail(Event $event, Account $account): ?array
    {
        $invoice = Invoice::query()->find($event->object_id);
        $customer = $invoice && $invoice->status === InvoiceStatus::Paid && $invoice->amount_paid > 0 && $invoice->hosted_token
            ? $this->recipient($invoice->customer_id)
            : null;

        if (! $customer) {
            return null;
        }

        return [$customer, new CustomerNotificationMail('invoice-paid', "Receipt for invoice {$invoice->number}", $account->name, $account->email, [
            'name' => $customer->name ?: $customer->email,
            'number' => $invoice->number,
            'amount' => Money::format($invoice->amount_paid, $invoice->currency),
            'paidAt' => ($invoice->paid_at ?? now())->toFormattedDateString(),
            'hostedUrl' => $invoice->hostedUrl(),
            'pdfUrl' => $invoice->pdfUrl(),
        ])];
    }

    /** @return array{0: Customer, 1: CustomerNotificationMail}|null */
    private function creditNoteMail(Event $event, Account $account): ?array
    {
        $note = CreditNote::query()->find($event->object_id);
        $customer = $note && $note->email_type !== 'none' && $note->status === 'issued' && $note->hosted_token
            ? $this->recipient($note->customer_id)
            : null;

        if (! $customer) {
            return null;
        }

        return [$customer, new CustomerNotificationMail('credit-note-created', "Credit note {$note->number} from {$account->name}", $account->name, $account->email, [
            'name' => $customer->name ?: $customer->email,
            'number' => $note->number,
            'invoiceNumber' => $note->invoice?->number,
            'amount' => Money::format($note->total, $note->currency),
            'memo' => $note->memo,
            'pdfUrl' => $note->pdfUrl(),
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

    /** @return array{0: Customer, 1: CustomerNotificationMail}|null */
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

        return [$customer, $trial
            ? new CustomerNotificationMail('trial-will-end', 'Your trial ends soon', $account->name, $account->email,
                $data + ['trialEnd' => $subscription->trial_end->toFormattedDateString()])
            : new CustomerNotificationMail('subscription-canceled', 'Your subscription was canceled', $account->name, $account->email,
                $data + ['canceledAt' => $subscription->canceled_at?->toFormattedDateString()])];
    }

    private function recipient(?string $customerId): ?Customer
    {
        $customer = $customerId ? Customer::query()->find($customerId) : null;

        return $customer && filter_var($customer->email, FILTER_VALIDATE_EMAIL) ? $customer : null;
    }
}
