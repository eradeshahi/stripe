<?php

namespace App\Http\Controllers;

use App\Billing\Enums\PaymentStatus;
use App\Billing\Payments\Providers\SandboxProvider;
use App\Billing\Support\BillingContext;
use App\Billing\Support\Locale;
use App\Models\Account;
use App\Models\Payment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The simulated checkout of the sandbox provider. The return token is the credential; only test-mode payments of the
 * simulator are found here. The choice is stored on the payment, then the customer goes through the normal return,
 * so the result is settled exactly like a gateway's.
 */
class SandboxCheckoutController extends Controller
{
    public function __construct(private BillingContext $context) {}

    public function show(string $token): Response
    {
        [$payment, $account] = $this->find($token);

        return $this->context->runAs($account, false, fn () => Locale::run(Locale::forCustomerId($payment->customer_id, $account), fn () => response()->view('payments.sandbox', [
            'account' => $account,
            'payment' => $payment,
            'invoice' => $payment->invoice()->first(),
            'open' => $payment->status === PaymentStatus::RequiresAction,
            'cards' => SandboxProvider::CARDS,
            'token' => $token,
        ])->withHeaders([
            'X-Robots-Tag' => 'noindex, nofollow',
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
            'X-Frame-Options' => 'DENY',
            'Content-Security-Policy' => "frame-ancestors 'none'",
        ])));
    }

    public function decide(Request $request, string $token): RedirectResponse
    {
        [$payment, $account] = $this->find($token);
        $data = $request->validate(['action' => ['required', 'in:pay,cancel'], 'card' => ['nullable', 'string', 'max:32']]);
        $card = preg_replace('/\D/', '', (string) ($data['card'] ?? ''));

        if ($data['action'] === 'pay' && ! SandboxProvider::isTestCard($card)) {
            // A real card number is refused and never stored.
            throw ValidationException::withMessages(['card' => __('Use one of the test card numbers listed below. Real cards are never accepted in test mode.')]);
        }

        if ($payment->status === PaymentStatus::RequiresAction) {
            $this->context->runAs($account, false, fn () => $payment->forceFill(['provider_details' => array_merge($payment->provider_details ?? [], [
                'sandbox' => ['action' => $data['action'], 'card' => $data['action'] === 'pay' ? $card : null],
            ])])->save());
        }

        return redirect()->route('payments.return', $token);
    }

    /** @return array{0: Payment, 1: Account} */
    private function find(string $token): array
    {
        $payment = strlen($token) >= 40
            ? Payment::withoutGlobalScopes()->where('return_token', $token)->where('livemode', false)->where('provider', SandboxProvider::KEY)->first()
            : null;
        $account = $payment ? Account::query()->find($payment->account_id) : null;
        abort_unless($payment && $account, 404);

        return [$payment, $account];
    }
}
