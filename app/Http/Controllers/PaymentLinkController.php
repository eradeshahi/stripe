<?php

namespace App\Http\Controllers;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\PaymentLinkService;
use App\Billing\Support\BillingContext;
use App\Billing\Support\Locale;
use App\Models\Account;
use App\Models\PaymentLink;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * Public payment link URL. The unguessable token only selects the link; every visit opens a new Checkout Session in
 * the link's own account and mode and redirects to its hosted page.
 */
class PaymentLinkController extends Controller
{
    public function __construct(private readonly BillingContext $context, private readonly PaymentLinkService $links) {}

    public function show(Request $request, string $token): BaseResponse
    {
        return $this->withLink($token, function (PaymentLink $link, Account $account) use ($request) {
            if (! $link->accepting()) {
                return $this->unavailable($account, $link->inactive_message);
            }

            // Link checkers and unfurlers probe with HEAD: answer without opening a session that would only expire.
            if ($request->isMethod('HEAD')) {
                return $this->secure(response('', 200));
            }

            try {
                $session = $this->links->checkoutSession($link, $this->prefill($request));
            } catch (BillingException) {
                // A price or product was archived, or the redirect target no longer passes the account's rules.
                return $this->unavailable($account);
            }

            return $this->secure(redirect()->away($session->url()));
        });
    }

    public function confirmation(string $token): BaseResponse
    {
        return $this->withLink($token, fn (PaymentLink $link, Account $account) => $this->secure(response(View::make('payment-links.confirmation', [
            'account' => $account,
            'message' => $link->after_completion['hosted_confirmation']['custom_message'] ?? null,
        ]))));
    }

    /** @param  callable(PaymentLink, Account): BaseResponse  $callback */
    private function withLink(string $token, callable $callback): BaseResponse
    {
        $link = PaymentLink::findByToken($token);
        $account = $link ? Account::query()->find($link->account_id) : null;

        abort_unless($link && $account, 404);

        return $this->context->runAs($account, (bool) $link->livemode, fn () => Locale::run(Locale::forAccount($account), fn () => $callback(PaymentLink::query()->findOrFail($link->id), $account)));
    }

    /** @return array{prefilled_email?: string, client_reference_id?: string, currency?: string} */
    private function prefill(Request $request): array
    {
        $email = $request->query('prefilled_email');
        $reference = $request->query('client_reference_id');
        $currency = $request->query('currency');

        return array_filter([
            'prefilled_email' => is_string($email) && strlen($email) <= 800 && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null,
            'client_reference_id' => is_string($reference) && preg_match('/^[A-Za-z0-9_-]{1,200}$/', $reference) ? $reference : null,
            'currency' => is_string($currency) && preg_match('/^[A-Za-z]{3}$/', $currency) ? strtolower($currency) : null,
        ]);
    }

    private function unavailable(Account $account, ?string $message = null): Response
    {
        return $this->secure(response(View::make('checkout.gone', ['account' => $account, 'message' => $message ?: __('This payment link is no longer available.')]), 410));
    }

    private function secure(BaseResponse $response): BaseResponse
    {
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'");

        return $response;
    }
}
