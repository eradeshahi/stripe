<?php

namespace App\Http\Middleware;

use App\Billing\Services\AuditLogger;
use App\Billing\Support\BillingContext;
use App\Models\Account;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Binds the signed-in user's selected account and Test/Live mode to BillingContext. It is a Livewire persistent
 * middleware: Livewire runs it in a throwaway pipeline before the component updates, so the context is activated
 * for the rest of the request and only released in terminate(). A stored account the user lost access to falls
 * back to the home account.
 */
class DashboardContext
{
    public function __construct(private BillingContext $context, private AuditLogger $audit) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if ($user instanceof User) {
            $account = $this->resolveAccount($user);

            abort_if($account === null, 403, 'This user does not belong to any account.');

            $request->attributes->set('dashboard.previous_context', $this->context->active()
                ? [$this->context->account(), $this->context->livemode(), $this->context->apiKey()]
                : null);
            // Live mode stays locked until the platform approves the account, and this session must have confirmed it
            // (ContextController / ConfirmPassword).
            $this->context->activate($account, $user->dashboard_livemode && $account->live_enabled
                && $request->hasSession() && $request->session()->get('security.live_confirmed', false));
            $this->audit->begin($user, $request->ip());
        }

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $previous = $request->attributes->get('dashboard.previous_context');

        $previous ? $this->context->activate(...$previous) : $this->context->clear();
        $this->audit->end();
    }

    private function resolveAccount(User $user): ?Account
    {
        $accounts = $user->accessibleAccounts();

        return $accounts->firstWhere('id', $user->current_account_id) ?? $accounts->first();
    }
}
