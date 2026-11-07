<?php

namespace App\Http\Controllers;

use App\Billing\Services\PricingTableService;
use App\Billing\Support\BillingContext;
use App\Billing\Support\Locale;
use App\Models\Account;
use App\Models\PricingTable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\View;

/**
 * Hosted pricing table, meant to be embedded in an iframe on the merchant's site. The public token only selects the
 * table; it grants nothing but this read-only page. This is the one hosted page that may be framed, and only by the
 * origins configured on the table (plus our own dashboard preview).
 */
class PricingTableController extends Controller
{
    public function __construct(private readonly BillingContext $context, private readonly PricingTableService $tables) {}

    public function show(Request $request, string $token): Response
    {
        $table = PricingTable::findByToken($token);
        $account = $table ? Account::query()->find($table->account_id) : null;

        abort_unless($table && $account, 404);

        return $this->context->runAs($account, (bool) $table->livemode, fn () => Locale::run(Locale::forAccount($account), function () use ($table, $account, $request) {
            $table = PricingTable::query()->findOrFail($table->id);
            $view = $table->active ? $this->tables->present($table, is_string($request->query('currency')) ? $request->query('currency') : null) : null;
            $nonce = base64_encode(random_bytes(16));

            $response = response(View::make('payment-links.pricing-table', [
                'account' => $account,
                'table' => $table,
                'nonce' => $nonce,
                'intervals' => $view['intervals'] ?? [],
                'columns' => $view['columns'] ?? [],
                'currency' => $view['currency'] ?? null,
                'currencies' => $view['currencies'] ?? [],
                'css' => $view['css'] ?? '',
                'available' => $view !== null && $view['columns'] !== [],
                'livemode' => (bool) $table->livemode,
            ]), $table->active ? 200 : 410);

            $ancestors = implode(' ', ["'self'", ...($table->allowed_origins ?? [])]);

            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
            $response->headers->set('Cache-Control', 'no-cache, private');
            $response->headers->set('Referrer-Policy', 'no-referrer');
            $response->headers->set('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; script-src 'nonce-{$nonce}'; base-uri 'none'; form-action 'none'; frame-ancestors {$ancestors}");

            return $response;
        }));
    }
}
