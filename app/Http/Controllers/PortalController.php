<?php

namespace App\Http\Controllers;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\AuditLogger;
use App\Billing\Services\PortalService;
use App\Billing\Services\PortalSessionService;
use App\Billing\Support\BillingContext;
use App\Billing\Support\Clock;
use App\Billing\Support\Locale;
use App\Models\Account;
use App\Models\BillingPortalConfiguration;
use App\Models\BillingPortalSession;
use App\Models\Coupon;
use App\Models\Price;
use App\Models\PromotionCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\View;

/**
 * Customer portal pages. The one-time /p/{token} link is swapped for an HttpOnly cookie; every other page
 * authenticates through that cookie and runs inside the tenant context stored on the session row.
 */
class PortalController extends Controller
{
    private const COOKIE = 'portal_session';

    public function __construct(
        private readonly BillingContext $context,
        private readonly PortalSessionService $sessions,
        private readonly PortalService $portal,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** Emailed links only show a button: mail scanners fetch every link, and a fetch must not use the link up. */
    public function open(Request $request, string $token): RedirectResponse|Response
    {
        $pending = $this->sessions->unopened($token);

        if ($pending?->emailed) {
            $account = Account::query()->findOrFail($pending->account_id);
            $page = $this->context->runAs($account, (bool) $pending->livemode, fn () => Locale::run(
                Locale::forCustomerId($pending->customer_id, $account),
                fn () => View::make('portal.open', ['account' => $account, 'action' => url('/p/'.$token), 'testMode' => ! $pending->livemode])->render(),
            ));

            return $this->secure(response($page));
        }

        return $this->claim($request, $token);
    }

    public function claim(Request $request, string $token): RedirectResponse|Response
    {
        $opened = $this->sessions->open($token);

        if (! $opened) {
            return $this->gone(__('This link has expired or was already used. Please request a new one.'));
        }

        $cookie = cookie(self::COOKIE, $opened['cookie'], PortalSessionService::ACCESS_TTL_MINUTES, '/', null, $request->isSecure(), true, false, 'lax');
        $flow = $opened['session']->flow;
        $target = match ($flow['type'] ?? null) {
            'subscription_cancel' => '/portal/subscriptions/'.$flow['subscription_cancel']['subscription'].'/cancel',
            'subscription_update' => '/portal/subscriptions/'.$flow['subscription_update']['subscription'].'/update',
            'subscription_update_confirm' => '/portal/subscriptions/'.$flow['subscription_update_confirm']['subscription'].'/update/confirm',
            'customer_update' => '/portal/customer',
            default => '/portal',
        };

        return $this->secure(redirect($target)->cookie($cookie));
    }

    public function home(Request $request): RedirectResponse|Response
    {
        return $this->withPortal($request, function (BillingPortalSession $session, Account $account, BillingPortalConfiguration $config) {
            $subscriptions = $this->portal->subscriptions($session);

            return $this->secure(response(View::make('portal.home', [
                'account' => $account,
                'session' => $session,
                'config' => $config,
                'customer' => $this->portal->customer($session),
                'subscriptions' => $subscriptions,
                'invoices' => $config->featureEnabled('invoice_history') ? $this->portal->invoices($session) : collect(),
                'portal' => $this->portal,
                'canSwitch' => $subscriptions->mapWithKeys(fn ($s) => [$s->id => $this->portal->switchOptions($config, $s) !== []]),
                'canPromote' => $subscriptions->mapWithKeys(fn ($s) => [$s->id => $this->portal->canApplyPromotion($config, $s)]),
                'canEditCustomer' => $this->portal->customerFields($config) !== [],
                'paymentMethods' => $this->portal->paymentMethods($session),
                'canSetDefaultMethod' => $this->portal->canSetDefaultPaymentMethod($config),
                'canAddMethod' => $this->portal->canAddPaymentMethod($session, $config),
                'testMode' => ! $session->livemode,
            ])));
        });
    }

    public function leave(Request $request): RedirectResponse|Response
    {
        return $this->withPortal($request, fn (BillingPortalSession $session) => $session->return_url ? redirect()->away($session->return_url) : redirect('/portal'));
    }

    public function pay(Request $request, string $invoice): RedirectResponse|Response
    {
        return $this->withPortal($request, function (BillingPortalSession $session) use ($invoice) {
            try {
                return redirect()->away($this->portal->payUrl($session, $invoice, url('/portal')));
            } catch (BillingException $e) {
                return redirect('/portal')->with('error', $e->getMessage());
            }
        });
    }

    public function cancelForm(Request $request, string $subscription): RedirectResponse|Response
    {
        return $this->withPortal($request, function (BillingPortalSession $session, Account $account, BillingPortalConfiguration $config) use ($subscription) {
            $sub = $this->portal->subscription($session, $subscription);

            if (! $this->portal->canCancel($config, $sub)) {
                return redirect('/portal')->with('error', __('This subscription cannot be canceled here.'));
            }

            return $this->secure(response(View::make('portal.cancel', [
                'account' => $account,
                'subscription' => $sub,
                'settings' => $config->feature('subscription_cancel'),
                'testMode' => ! $session->livemode,
            ])));
        });
    }

    public function cancel(Request $request, string $subscription): RedirectResponse|Response
    {
        return $this->withPortal($request, function (BillingPortalSession $session, Account $account, BillingPortalConfiguration $config) use ($request, $subscription) {
            $data = $request->validate(['feedback' => ['nullable', 'string', 'max:40'], 'comment' => ['nullable', 'string', 'max:5000']]);

            return $this->act($session, $account, 'subscription_cancel', __('Your subscription was canceled.'), fn () => $this->portal->cancel(
                $config,
                $this->portal->subscription($session, $subscription),
                $data['feedback'] ?? null,
                $data['comment'] ?? null,
            ), 'portal.subscription_cancel');
        });
    }

    public function reactivate(Request $request, string $subscription): RedirectResponse|Response
    {
        return $this->withPortal($request, fn (BillingPortalSession $session, Account $account, BillingPortalConfiguration $config) => $this->act(
            $session,
            $account,
            null,
            'Your subscription will renew as usual.',
            fn () => $this->portal->reactivate($config, $this->portal->subscription($session, $subscription)),
            'portal.subscription_reactivate',
        ));
    }

    public function updateForm(Request $request, string $subscription): RedirectResponse|Response
    {
        return $this->withPortal($request, function (BillingPortalSession $session, Account $account, BillingPortalConfiguration $config) use ($subscription) {
            $sub = $this->portal->subscription($session, $subscription);
            $options = $this->portal->switchOptions($config, $sub);

            if ($options === []) {
                return redirect('/portal')->with('error', __('This subscription cannot be changed here.'));
            }

            return $this->secure(response(View::make('portal.update', [
                'account' => $account,
                'subscription' => $sub,
                'options' => $options,
                'canPromote' => $this->portal->canApplyPromotion($config, $sub),
                'testMode' => ! $session->livemode,
            ])));
        });
    }

    public function update(Request $request, string $subscription): RedirectResponse|Response
    {
        return $this->withPortal($request, function (BillingPortalSession $session, Account $account, BillingPortalConfiguration $config) use ($request, $subscription) {
            $data = $request->validate(['price' => ['required', 'string', 'max:60'], 'quantity' => ['nullable', 'integer', 'min:1', 'max:999999']]);

            return $this->act($session, $account, 'subscription_update', __('Your plan was updated.'), fn () => $this->portal->switchPrice(
                $config,
                $this->portal->subscription($session, $subscription),
                $data['price'],
                isset($data['quantity']) ? (int) $data['quantity'] : null,
            ), 'portal.subscription_update');
        });
    }

    public function confirmForm(Request $request, string $subscription): RedirectResponse|Response
    {
        return $this->withPortal($request, function (BillingPortalSession $session, Account $account, BillingPortalConfiguration $config) use ($subscription) {
            $flow = $session->flow ?? [];
            $payload = $flow['subscription_update_confirm'] ?? null;

            if (! $payload || $payload['subscription'] !== $subscription || ! empty($flow['completed_at'])) {
                return redirect('/portal')->with('error', __('There is no pending change to confirm.'));
            }

            $sub = $this->portal->subscription($session, $subscription);
            $entry = $payload['items'][0];
            $item = $sub->items->firstWhere('id', $entry['id']);
            $price = isset($entry['price']) ? Price::query()->with('product')->find($entry['price']) : null;

            $discounts = collect($payload['discounts'] ?? [])->map(function (array $d): string {
                $code = isset($d['promotion_code']) ? PromotionCode::query()->with('coupon')->find($d['promotion_code']) : null;
                $coupon = $code?->coupon ?? (isset($d['coupon']) ? Coupon::findPublic($d['coupon']) : null);

                return trim(($coupon?->name ?? 'Discount').($code ? " ({$code->code})" : ''));
            });

            return $this->secure(response(View::make('portal.confirm', [
                'account' => $account,
                'subscription' => $sub,
                'current' => $item,
                'price' => $price,
                'quantity' => $entry['quantity'] ?? null,
                'discounts' => $discounts,
                'testMode' => ! $session->livemode,
            ])));
        });
    }

    public function confirm(Request $request, string $subscription): RedirectResponse|Response
    {
        return $this->withPortal($request, function (BillingPortalSession $session, Account $account, BillingPortalConfiguration $config) use ($subscription) {
            if (($session->flow['subscription_update_confirm']['subscription'] ?? null) !== $subscription) {
                return redirect('/portal')->with('error', __('There is no pending change to confirm.'));
            }

            return $this->act($session, $account, 'subscription_update_confirm', __('Your plan was updated.'), fn () => $this->portal->confirmUpdate($session, $config), 'portal.subscription_update_confirm');
        });
    }

    public function promotionCode(Request $request, string $subscription): RedirectResponse|Response
    {
        return $this->withPortal($request, function (BillingPortalSession $session, Account $account, BillingPortalConfiguration $config) use ($request, $subscription) {
            $data = $request->validate(['promotion_code' => ['required', 'string', 'max:500']]);

            return $this->act($session, $account, null, __('Your promotion code was applied.'), fn () => $this->portal->applyPromotionCode(
                $config,
                $this->portal->subscription($session, $subscription),
                $data['promotion_code'],
            ), 'portal.promotion_code_apply');
        });
    }

    public function defaultPaymentMethod(Request $request, string $method): RedirectResponse|Response
    {
        return $this->withPortal($request, fn (BillingPortalSession $session, Account $account, BillingPortalConfiguration $config) => $this->act(
            $session,
            $account,
            null,
            'Your default payment method was updated.',
            fn () => $this->portal->setDefaultPaymentMethod($session, $config, $method),
            'portal.payment_method_default',
        ));
    }

    public function addPaymentMethod(Request $request): RedirectResponse|Response
    {
        return $this->withPortal($request, function (BillingPortalSession $session, Account $account, BillingPortalConfiguration $config) {
            try {
                return redirect()->away($this->portal->addPaymentMethodUrl($session, $config, url('/portal')));
            } catch (BillingException $e) {
                return redirect('/portal')->with('error', $e->getMessage());
            }
        });
    }

    public function customerForm(Request $request): RedirectResponse|Response
    {
        return $this->withPortal($request, function (BillingPortalSession $session, Account $account, BillingPortalConfiguration $config) {
            $fields = $this->portal->customerFields($config);

            if ($fields === []) {
                return $this->disabled();
            }

            return $this->secure(response(View::make('portal.customer', [
                'account' => $account,
                'customer' => $this->portal->customer($session)->load('taxIds'),
                'fields' => $fields,
                'testMode' => ! $session->livemode,
            ])));
        });
    }

    public function customerUpdate(Request $request): RedirectResponse|Response
    {
        return $this->withPortal($request, function (BillingPortalSession $session, Account $account, BillingPortalConfiguration $config) use ($request) {
            if ($this->portal->customerFields($config) === []) {
                return $this->disabled();
            }

            return $this->act($session, $account, 'customer_update', __('Your details were updated.'), fn () => $this->portal->updateCustomer($session, $config, $request->all(), $request->ip()));
        });
    }

    /** Runs a portal action and routes the customer to what the deep-link flow asked for afterwards. */
    private function act(BillingPortalSession $session, Account $account, ?string $flowType, string $message, callable $action, ?string $audit = null): RedirectResponse|Response
    {
        try {
            $result = $action();
        } catch (BillingException $e) {
            return back()->with('error', $e->getMessage());
        }

        if ($audit !== null && $result instanceof Model) {
            $this->audit->recordPortal($session->customer_id, $audit, $result, null, ['portal_session' => $session->id], request()->ip());
        }

        $after = $flowType !== null && ($session->flow['type'] ?? null) === $flowType ? ($session->flow['after_completion'] ?? []) : [];

        return match ($after['type'] ?? 'portal_homepage') {
            'redirect' => redirect()->away($after['redirect']['return_url']),
            'hosted_confirmation' => $this->secure(response(View::make('portal.confirmation', [
                'account' => $account,
                'message' => $after['hosted_confirmation']['custom_message'] ?? $message,
                'testMode' => ! $session->livemode,
            ]))),
            default => redirect('/portal')->with('status', $message),
        };
    }

    /** @param  callable(BillingPortalSession, Account, BillingPortalConfiguration): mixed  $callback */
    private function withPortal(Request $request, callable $callback): mixed
    {
        $auth = $this->sessions->authenticate($request->cookie(self::COOKIE));

        if (! $auth) {
            return $this->gone(__('Your session has expired. Please return to the merchant and open the portal again.'));
        }

        return $this->context->runAs($auth['account'], (bool) $auth['session']->livemode, fn () => Locale::run(Locale::forCustomerId($auth['session']->customer_id, $auth['account']), fn () => $this->clock->forCustomer($auth['session']->customer_id, function () use ($auth, $callback) {
            $session = BillingPortalSession::query()->with('configuration')->findOrFail($auth['session']->id);

            try {
                return $callback($session, $auth['account'], $session->configuration);
            } catch (BillingException $e) {
                return $this->secure(response(View::make('portal.gone', ['title' => __('Not available'), 'message' => $e->getMessage()]), $e->status));
            }
        })));
    }

    private function disabled(): Response
    {
        return $this->secure(response(View::make('portal.gone', ['title' => __('Not available'), 'message' => __('This option is not available.')]), 403));
    }

    private function gone(string $message): Response
    {
        return $this->secure(response(View::make('portal.gone', ['message' => $message]), 410));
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
