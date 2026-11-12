<?php

namespace App\Http\Controllers;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Services\CheckoutService;
use App\Billing\Support\BillingContext;
use App\Billing\Support\Clock;
use App\Billing\Support\Locale;
use App\Models\Account;
use App\Models\CheckoutSession;
use App\Models\Invoice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\View;

/**
 * Hosted checkout page. The unguessable token in the URL is the only credential: the tenant context is taken from
 * the session it points to, never from the request.
 */
class HostedCheckoutController extends Controller
{
    public function __construct(private readonly BillingContext $context, private readonly CheckoutService $checkout, private readonly Clock $clock) {}

    public function show(string $token): RedirectResponse|Response
    {
        return $this->withSession($token, function (CheckoutSession $session, Account $account) use ($token) {
            if ($session->status === 'expired') {
                return $this->gone($account, __('This checkout session has expired.'));
            }

            if ($session->status === 'complete' && $session->payment_status !== 'unpaid') {
                return redirect()->away($session->successRedirect());
            }

            if ($session->status === 'complete' && $session->invoice_id && Invoice::query()->whereKey($session->invoice_id)->value('status') === InvoiceStatus::Void) {
                return $this->gone($account, __('The payment for this checkout was not completed in time.'));
            }

            $session->load('items.price');

            if ($session->status === 'complete') {
                return $this->secure(response(View::make('checkout.waiting', [
                    'session' => $session,
                    'account' => $account,
                    'payUrl' => url("/c/pay/{$token}"),
                    'choices' => $this->checkout->paymentChoices($session),
                ])));
            }

            return $this->secure(response(View::make('checkout.page', [
                'session' => $session,
                'account' => $account,
                'customer' => $session->customer,
                'action' => url("/c/pay/{$token}"),
                'choices' => $session->amount_total > 0 ? $this->checkout->paymentChoices($session) : [],
            ])));
        });
    }

    public function submit(Request $request, string $token): RedirectResponse|Response
    {
        return $this->withSession($token, function (CheckoutSession $session, Account $account) use ($request, $token) {
            $back = redirect("/c/pay/{$token}");

            if ($session->status === 'expired') {
                return $this->gone($account, __('This checkout session has expired.'));
            }

            try {
                if ($session->isOpen()) {
                    $session = $this->checkout->complete($session, $request->only(['email', 'name', 'address', 'promotion_code', 'quantities', 'phone', 'shipping', 'terms_of_service']));
                }

                if ($session->payment_status === 'unpaid') {
                    $target = $this->checkout->startPayment($session, is_string($request->input('gateway')) ? $request->input('gateway') : null)?->redirect_url;

                    return $target && preg_match('#^https?://#i', $target) ? redirect()->away($target) : $back;
                }
            } catch (BillingException $e) {
                return $e->status === 410 ? $this->gone($account, $e->getMessage()) : $back->withInput($request->except('_token'))->with('error', $e->getMessage());
            }

            return redirect()->away($session->successRedirect());
        });
    }

    /** @param  callable(CheckoutSession, Account): mixed  $callback */
    private function withSession(string $token, callable $callback): mixed
    {
        $found = strlen($token) >= 32 ? CheckoutSession::withoutGlobalScopes()->where('secret_hash', hash('sha256', $token))->first() : null;
        $account = $found ? Account::query()->find($found->account_id) : null;

        abort_unless($found && $account, 404);

        return $this->context->runAs($account, (bool) $found->livemode, fn () => Locale::run(Locale::forCustomerId($found->customer_id, $account), fn () => $this->clock->forCustomer($found->customer_id, function () use ($found, $account, $callback) {
            $session = $this->checkout->refresh(CheckoutSession::query()->findOrFail($found->id));

            // A setup session runs on the gateway's page; this page never completes one.
            if ($session->mode === 'setup') {
                return $session->url() ? redirect()->away($session->url()) : $this->gone($account, __('This checkout session is no longer open.'));
            }

            return $callback($session, $account);
        })));
    }

    private function gone(Account $account, string $message): Response
    {
        return $this->secure(response(View::make('checkout.gone', ['account' => $account, 'message' => $message]), 410));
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
