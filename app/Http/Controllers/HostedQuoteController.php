<?php

namespace App\Http\Controllers;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\QuoteService;
use App\Billing\Support\BillingContext;
use App\Billing\Support\Clock;
use App\Billing\Support\Locale;
use App\Models\Account;
use App\Models\Invoice;
use App\Models\Quote;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\View;
use Illuminate\Validation\ValidationException;

/**
 * Customer-facing quote page. The unguessable token (only set once the quote is finalized) is the only credential:
 * the tenant context is derived from the quote it points to, never from the request.
 */
class HostedQuoteController extends Controller
{
    public function __construct(private readonly BillingContext $context, private readonly QuoteService $quotes, private readonly Clock $clock) {}

    public function show(string $token): Response
    {
        return $this->withQuote($token, function (Quote $quote, Account $account): Response {
            $invoice = $quote->invoice_id ? Invoice::query()->find($quote->invoice_id) : null;

            return $this->secure(response(View::make('hosted.quote', [
                'quote' => $quote->load(['lineItems', 'customer']),
                'account' => $account,
                'testMode' => ! $quote->livemode,
                'invoiceUrl' => $invoice?->hostedUrl(),
            ])));
        });
    }

    public function accept(string $token): RedirectResponse|Response
    {
        return $this->withQuote($token, function (Quote $quote) use ($token): RedirectResponse {
            try {
                // A repeated submit of an accepted quote just shows the confirmation.
                $quote->isOpen() && $this->quotes->accept($quote);
            } catch (BillingException|ValidationException $e) {
                return redirect("/q/{$token}")->with('error', $e instanceof BillingException ? $e->getMessage() : __('This quote cannot be accepted.'));
            }

            return redirect("/q/{$token}");
        });
    }

    public function pdf(string $token): Response
    {
        return $this->withQuote($token, function (Quote $quote, Account $account): Response {
            $quote->load(['lineItems', 'customer']);

            return $this->secure(Pdf::loadView('hosted.pdf-quote', ['quote' => $quote, 'account' => $account, 'testMode' => ! $quote->livemode])
                ->download('quote-'.HostedInvoiceController::fileName((string) $quote->number).'.pdf'));
        });
    }

    /** @param  callable(Quote, Account): mixed  $callback */
    private function withQuote(string $token, callable $callback): mixed
    {
        $found = strlen($token) >= 32 ? Quote::withoutGlobalScopes()->where('hosted_token', $token)->first() : null;
        $account = $found ? Account::query()->find($found->account_id) : null;

        abort_unless($found && $account, 404);

        // Expiry is judged on the customer's test clock time, like the engine does.
        return $this->context->runAs($account, (bool) $found->livemode, fn () => Locale::run(Locale::forCustomerId($found->customer_id, $account), fn () => $this->clock->forCustomer($found->customer_id, function () use ($found, $account, $callback) {
            $quote = $this->quotes->refresh(Quote::query()->findOrFail($found->id));

            if ($quote->status === 'canceled') {
                return $this->secure(response(View::make('hosted.quote-gone', ['account' => $account]), 410));
            }

            return $callback($quote, $account);
        })));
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
