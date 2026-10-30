<?php

namespace App\Http\Controllers;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Services\PaymentService;
use App\Billing\Support\BillingContext;
use App\Models\Account;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\TaxRate;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\View;

/**
 * Customer-facing invoice page and PDFs. The unguessable token is the only credential: the tenant context is
 * derived from the invoice it points to, never from the request.
 */
class HostedInvoiceController extends Controller
{
    private const LIFETIME_DAYS = 30;

    private const MAX_LIFETIME_DAYS = 120;

    public function __construct(private readonly BillingContext $context, private readonly PaymentService $payments) {}

    public function show(string $token): Response
    {
        return $this->withInvoice($token, function (Invoice $invoice, Account $account): Response {
            $invoice->load(['lines', 'customer', 'creditNotes' => fn ($q) => $q->where('status', 'issued')]);

            return $this->secure(response(View::make('hosted.invoice', $this->data($invoice, $account) + [
                'canPay' => $invoice->status === InvoiceStatus::Open && $invoice->amount_remaining > 0 && $this->canPay(),
                'payUrl' => url("/i/{$invoice->hosted_token}/pay"),
                'pdfUrl' => $invoice->pdfUrl(),
            ])));
        });
    }

    public function pdf(string $token): Response
    {
        return $this->withInvoice($token, function (Invoice $invoice, Account $account): Response {
            $invoice->load(['lines', 'customer', 'creditNotes' => fn ($q) => $q->where('status', 'issued')]);
            $name = $invoice->number ?? $invoice->id;

            return $this->secure(Pdf::loadView('hosted.pdf-invoice', $this->data($invoice, $account))->download("invoice-{$name}.pdf"));
        });
    }

    public function pay(string $token): RedirectResponse|Response
    {
        return $this->withInvoice($token, function (Invoice $invoice) {
            if ($invoice->status !== InvoiceStatus::Open || ! $this->canPay()) {
                return back()->with('error', 'This invoice cannot be paid online.');
            }

            try {
                $payment = $this->payments->start($invoice, null, ['return_url' => url("/i/{$invoice->hosted_token}")]);
            } catch (BillingException $e) {
                return back()->with('error', $e->getMessage());
            }

            $target = $payment->redirect_url;

            return $target && preg_match('#^https?://#i', $target) ? redirect()->away($target) : back()->with('error', 'The payment could not be started.');
        });
    }

    public function creditNotePdf(string $token): Response
    {
        $note = strlen($token) >= 32 ? CreditNote::withoutGlobalScopes()->where('hosted_token', $token)->first() : null;
        $account = $note ? Account::query()->find($note->account_id) : null;

        abort_unless($note && $account, 404);

        return $this->context->runAs($account, (bool) $note->livemode, function () use ($note, $account): Response {
            $note = CreditNote::query()->with(['lines', 'invoice', 'customer'])->findOrFail($note->id);

            return $this->secure(Pdf::loadView('hosted.pdf-credit-note', [
                'note' => $note,
                'invoice' => $note->invoice,
                'account' => $account,
                'rates' => $this->rates($note->total_taxes ?? []),
            ])->download('credit-note-'.($note->number ?? $note->id).'.pdf'));
        });
    }

    /** @param  callable(Invoice, Account): mixed  $callback */
    private function withInvoice(string $token, callable $callback): mixed
    {
        $found = strlen($token) >= 32 ? Invoice::withoutGlobalScopes()->where('hosted_token', $token)->first() : null;
        $account = $found ? Account::query()->find($found->account_id) : null;

        abort_unless($found && $account, 404);

        if ($this->expired($found)) {
            return $this->secure(response(View::make('hosted.gone', ['account' => $account]), 410));
        }

        return $this->context->runAs($account, (bool) $found->livemode, function () use ($found, $account, $callback) {
            return $callback(Invoice::query()->findOrFail($found->id), $account);
        });
    }

    private function expired(Invoice $invoice): bool
    {
        $finalized = $invoice->finalized_at ?? CarbonImmutable::now();
        $base = $invoice->due_date ?? $finalized;

        return now()->greaterThan($base->addDays(self::LIFETIME_DAYS)) || now()->greaterThan($finalized->addDays(self::MAX_LIFETIME_DAYS));
    }

    private function canPay(): bool
    {
        $default = config('billing.payments.default');

        return match ($default) {
            'fake' => ! app()->isProduction(),
            default => filled(config("billing.payments.providers.{$default}.endpoint")),
        };
    }

    /** @return array<string, mixed> */
    private function data(Invoice $invoice, Account $account): array
    {
        return [
            'invoice' => $invoice,
            'account' => $account,
            'notes' => $invoice->creditNotes,
            'rates' => $this->rates($invoice->total_taxes ?? []),
            'testMode' => ! $invoice->livemode,
        ];
    }

    /**
     * @param  list<array{tax_rate: string}>  $taxes
     * @return Collection<string, TaxRate>
     */
    private function rates(array $taxes)
    {
        return TaxRate::query()->whereIn('id', array_column($taxes, 'tax_rate'))->get()->keyBy('id');
    }

    private function secure(mixed $response): mixed
    {
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
