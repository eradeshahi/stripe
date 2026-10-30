<?php

namespace App\Http\Controllers;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\PortalService;
use App\Billing\Services\PortalSessionService;
use App\Billing\Support\BillingContext;
use App\Models\Account;
use App\Models\BillingPortalConfiguration;
use App\Models\BillingPortalSession;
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
    ) {}

    public function open(Request $request, string $token): RedirectResponse|Response
    {
        $opened = $this->sessions->open($token);

        if (! $opened) {
            return $this->gone('This link has expired or was already used. Please request a new one.');
        }

        $cookie = cookie(self::COOKIE, $opened['cookie'], PortalSessionService::ACCESS_TTL_MINUTES, '/', null, $request->isSecure(), true, false, 'lax');
        $flow = $opened['session']->flow;
        $target = match ($flow['type'] ?? null) {
            'subscription_cancel' => '/portal/subscriptions/'.$flow['subscription_cancel']['subscription'].'/cancel',
            'subscription_update' => '/portal/subscriptions/'.$flow['subscription_update']['subscription'].'/update',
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
                return redirect('/portal')->with('error', 'This subscription cannot be canceled here.');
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

            return $this->act($session, $account, 'subscription_cancel', 'Your subscription was canceled.', fn () => $this->portal->cancel(
                $config,
                $this->portal->subscription($session, $subscription),
                $data['feedback'] ?? null,
                $data['comment'] ?? null,
            ));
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
        ));
    }

    public function updateForm(Request $request, string $subscription): RedirectResponse|Response
    {
        return $this->withPortal($request, function (BillingPortalSession $session, Account $account, BillingPortalConfiguration $config) use ($subscription) {
            $sub = $this->portal->subscription($session, $subscription);
            $options = $this->portal->switchOptions($config, $sub);

            if ($options === []) {
                return redirect('/portal')->with('error', 'This subscription cannot be changed here.');
            }

            return $this->secure(response(View::make('portal.update', [
                'account' => $account,
                'subscription' => $sub,
                'options' => $options,
                'testMode' => ! $session->livemode,
            ])));
        });
    }

    public function update(Request $request, string $subscription): RedirectResponse|Response
    {
        return $this->withPortal($request, function (BillingPortalSession $session, Account $account, BillingPortalConfiguration $config) use ($request, $subscription) {
            $data = $request->validate(['price' => ['required', 'string', 'max:60'], 'quantity' => ['nullable', 'integer', 'min:1', 'max:999999']]);

            return $this->act($session, $account, 'subscription_update', 'Your plan was updated.', fn () => $this->portal->switchPrice(
                $config,
                $this->portal->subscription($session, $subscription),
                $data['price'],
                isset($data['quantity']) ? (int) $data['quantity'] : null,
            ));
        });
    }

    /** Runs a portal action and routes the customer to what the deep-link flow asked for afterwards. */
    private function act(BillingPortalSession $session, Account $account, ?string $flowType, string $message, callable $action): RedirectResponse|Response
    {
        try {
            $action();
        } catch (BillingException $e) {
            return back()->with('error', $e->getMessage());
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
            return $this->gone('Your session has expired. Please return to the merchant and open the portal again.');
        }

        return $this->context->runAs($auth['account'], (bool) $auth['session']->livemode, function () use ($auth, $callback) {
            $session = BillingPortalSession::query()->with('configuration')->findOrFail($auth['session']->id);

            return $callback($session, $auth['account'], $session->configuration);
        });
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

        return $response;
    }
}
