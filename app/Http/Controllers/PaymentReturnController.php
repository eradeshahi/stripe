<?php

namespace App\Http\Controllers;

use App\Billing\Enums\PaymentStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Payments\Gateways\PaymentRedirect;
use App\Billing\Services\PaymentService;
use App\Billing\Support\BillingContext;
use App\Billing\Support\Locale;
use App\Models\Account;
use App\Models\Payment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;

/** Hosted pages of the gateway round trip: the POST redirect form, and the customer's return. */
class PaymentReturnController extends Controller
{
    public function __construct(private readonly PaymentService $payments, private readonly BillingContext $context) {}

    public function return(Request $request, string $token): RedirectResponse|Response
    {
        try {
            $payment = $this->payments->handleReturn($token, $request);
        } catch (BillingException $e) {
            abort_if($e->status === 404, 404);

            // An amount mismatch or a gateway refusal: nothing was settled; the payment keeps its status.
            Log::warning('Payment return could not be settled.', ['code' => $e->errorCode, 'message' => $e->getMessage()]);
            $payment = Payment::withoutGlobalScopes()->where('return_token', $token)->firstOrFail();
        }

        return $this->finish($payment);
    }

    public function redirect(string $payment): RedirectResponse|Response
    {
        $found = Payment::withoutGlobalScopes()->find($payment);
        abort_unless($found, 404);

        $redirect = PaymentRedirect::fromArray($found->redirect);

        if ($found->status !== PaymentStatus::RequiresAction || ! $redirect?->isPost() || ! $redirect->isSafe()) {
            return $this->finish($found);
        }

        $nonce = Str::random(32);

        return $this->secure(response(View::make('payments.redirect', ['redirect' => $redirect, 'nonce' => $nonce])), "script-src 'nonce-{$nonce}'");
    }

    private function finish(Payment $payment): RedirectResponse|Response
    {
        if ($payment->return_url) {
            [$base, $fragment] = array_pad(explode('#', $payment->return_url, 2), 2, null);
            $glue = str_contains($base, '?') ? '&' : '?';

            return $this->secure(redirect()->away($base.$glue.http_build_query(['payment' => $payment->id, 'payment_status' => $payment->status->value]).($fragment !== null ? '#'.$fragment : '')));
        }

        $account = Account::query()->findOrFail($payment->account_id);

        return $this->context->runAs($account, (bool) $payment->livemode, fn () => Locale::run(Locale::forCustomerId($payment->customer_id, $account), fn () => $this->secure(response(View::make('payments.result', [
            'payment' => $payment,
            'account' => $account,
        ])))));
    }

    private function secure(mixed $response, string $script = "script-src 'none'"): mixed
    {
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; {$script}; style-src 'unsafe-inline'; font-src 'self'; base-uri 'none'; frame-ancestors 'none'");

        return $response;
    }
}
