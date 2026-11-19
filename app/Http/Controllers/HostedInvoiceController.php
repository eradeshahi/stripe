<?php

namespace App\Http\Controllers;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\PaymentStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Payments\Gateways\GatewayResolver;
use App\Billing\Payments\Gateways\GatewayTarget;
use App\Billing\Services\PaymentService;
use App\Billing\Support\BillingContext;
use App\Billing\Support\Clock;
use App\Billing\Support\Locale;
use App\Models\Account;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\TaxRate;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\View;

/**
 * Customer-facing invoice page and PDFs. The unguessable token is the only credential: the tenant context is
 * derived from the invoice it points to, never from the request.
 */
class HostedInvoiceController extends Controller
{
    public function __construct(
        private readonly BillingContext $context,
        private readonly PaymentService $payments,
        private readonly Clock $clock,
        private readonly GatewayResolver $gateways,
    ) {}

    public function show(Request $request, string $token): Response
    {
        return $this->withInvoice($token, function (Invoice $invoice, Account $account) use ($request): Response {
            $invoice->load(['lines', 'customer', 'creditNotes' => fn ($q) => $q->where('status', 'issued')]);

            $choices = $this->choices($invoice);
            // Back from a gateway: the stored outcome of that payment of this invoice, never the query string's.
            $returned = is_string($request->query('payment')) ? Payment::query()->where('invoice_id', $invoice->id)->find($request->query('payment')) : null;

            return $this->secure(response(View::make('hosted.invoice', $this->data($invoice, $account) + [
                'canPay' => $choices !== [],
                'choices' => $choices,
                'paymentOutcome' => match ($returned?->status) {
                    PaymentStatus::Failed => __('Your payment was declined: :reason You can try again.', ['reason' => $returned->failure_message ?: $returned->failure_code]),
                    PaymentStatus::Canceled => __('The payment was canceled. You can try again.'),
                    default => null,
                },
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

            return $this->secure(Pdf::loadView('hosted.pdf-invoice', $this->data($invoice, $account))->download('invoice-'.self::fileName($name).'.pdf'));
        });
    }

    public function pay(Request $request, string $token): RedirectResponse|Response
    {
        return $this->withInvoice($token, function (Invoice $invoice) use ($request) {
            $choices = $this->choices($invoice);
            $chosen = $request->input('gateway');

            if ($choices === []) {
                return back()->with('error', __('This invoice cannot be paid online.'));
            }

            if (count($choices) > 1 && ! in_array($chosen, array_map(fn (GatewayTarget $c) => $c->gatewayId(), $choices), true)) {
                return back()->with('error', __('Choose how you want to pay.'));
            }

            try {
                $payment = $this->payments->start($invoice, null, [
                    'return_url' => url("/i/{$invoice->hosted_token}"),
                    'payment_gateway' => count($choices) > 1 ? $chosen : $choices[0]->gatewayId(),
                ]);
            } catch (BillingException $e) {
                return back()->with('error', $e->getMessage());
            }

            $target = $payment->redirect_url;

            return $target && preg_match('#^https?://#i', $target) ? redirect()->away($target) : back()->with('error', __('The payment could not be started.'));
        });
    }

    public function creditNote(string $token): Response
    {
        return $this->withNote($token, fn (CreditNote $note, Account $account): Response => $this->secure(response(View::make('hosted.credit-note', $this->noteData($note, $account) + [
            'testMode' => ! $note->livemode,
            'pdfUrl' => $note->pdfUrl(),
            'invoiceUrl' => $note->invoice?->hosted_token ? $note->invoice->hostedUrl() : null,
        ]))));
    }

    /** Invoice numbers may hold a slash or other characters a download file name cannot. */
    public static function fileName(string $number): string
    {
        return trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $number), '-') ?: 'document';
    }

    public function creditNotePdf(string $token): Response
    {
        return $this->withNote($token, fn (CreditNote $note, Account $account): Response => $this->secure(Pdf::loadView('hosted.pdf-credit-note', $this->noteData($note, $account))->download('credit-note-'.self::fileName((string) ($note->number ?? $note->id)).'.pdf')));
    }

    /** @param  callable(CreditNote, Account): mixed  $callback */
    private function withNote(string $token, callable $callback): mixed
    {
        $found = strlen($token) >= 32 ? CreditNote::withoutGlobalScopes()->where('hosted_token', $token)->first() : null;
        $account = $found ? Account::query()->find($found->account_id) : null;

        abort_unless($found && $account, 404);

        return $this->context->runAs($account, (bool) $found->livemode, fn () => Locale::run(Locale::forCustomerId($found->customer_id, $account), fn () => $callback(
            CreditNote::query()->with(['lines', 'invoice', 'customer'])->findOrFail($found->id),
            $account,
        )));
    }

    /** @return array<string, mixed> */
    private function noteData(CreditNote $note, Account $account): array
    {
        return [
            'note' => $note,
            'invoice' => $note->invoice,
            'account' => $account,
            'rates' => $this->rates($note->total_taxes ?? []),
        ];
    }

    /** @param  callable(Invoice, Account): mixed  $callback */
    private function withInvoice(string $token, callable $callback): mixed
    {
        $found = strlen($token) >= 32 ? Invoice::withoutGlobalScopes()->where('hosted_token', $token)->first() : null;
        $account = $found ? Account::query()->find($found->account_id) : null;

        abort_unless($found && $account, 404);

        // Expiry anchors (finalized_at, due_date, renewals) are on the customer's test clock time, so is the check.
        return $this->context->runAs($account, (bool) $found->livemode, fn () => Locale::run(Locale::forCustomerId($found->customer_id, $account), fn () => $this->clock->forCustomer($found->customer_id, function () use ($found, $account, $callback) {
            if (now()->greaterThan($found->hostedLinkExpiresAt())) {
                return $this->secure(response(View::make('hosted.gone', ['account' => $account]), 410));
            }

            return $callback(Invoice::query()->findOrFail($found->id), $account);
        })));
    }

    /** @return list<GatewayTarget> where this invoice can be paid online; none = pay the merchant directly */
    private function choices(Invoice $invoice): array
    {
        return $invoice->status === InvoiceStatus::Open && $invoice->amount_remaining > 0
            ? $this->gateways->choices($invoice->currency, $invoice->amount_remaining)
            : [];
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
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'");

        return $response;
    }
}
