<?php

/**
 * One racing process of the MySQL concurrency tests (see RunsRaces). Boots the app once, then for every round reads
 * its operation, announces it is ready, spins on the round's go file and runs the operation the moment it appears.
 *
 * usage: php worker.php <dir> <index>
 */

use App\Billing\Enums\UserRole;
use App\Billing\Payments\CallbackGuard;
use App\Billing\Exceptions\BillingException;
use App\Billing\Services\BillingEngine;
use App\Billing\Services\CheckoutService;
use App\Billing\Services\DunningService;
use App\Billing\Services\PlatformAccounts;
use App\Billing\Support\BillingContext;
use App\Billing\Support\Clock;
use App\Filament\Support\TeamManager;
use App\Models\Account;
use App\Models\CheckoutSession;
use App\Models\User;
use App\Security\PasswordConfirmation;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;

[, $dir, $index] = $argv;
$base = dirname(__DIR__, 3);

require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();

$put = fn (string $name, string $content = '') => file_put_contents("{$dir}/{$name}", $content);
$wait = function (string $name, float $seconds = 90) use ($dir): bool {
    $until = microtime(true) + $seconds;

    while (! file_exists("{$dir}/{$name}")) {
        if (microtime(true) > $until) {
            return false;
        }

        clearstatcache(true);
        usleep(200);
    }

    return true;
};

$operations = [
    'team' => function (array $a) use ($app): array {
        Auth::setUser(User::query()->findOrFail($a['actor']));
        session()->put(PasswordConfirmation::SESSION_KEY, time());
        $app->make(BillingContext::class)->activate(Account::query()->findOrFail($a['account']), false);
        $manager = $app->make(TeamManager::class);
        $target = User::query()->findOrFail($a['target']);

        $a['action'] === 'remove' ? $manager->remove($target) : $manager->changeRole($target, UserRole::from($a['role']));

        return [];
    },
    'platform' => function (array $a) use ($app): array {
        session()->put(PasswordConfirmation::SESSION_KEY, time());

        return ['applied' => $app->make(PlatformAccounts::class)->{$a['method']}(User::query()->findOrFail($a['admin']), Account::query()->findOrFail($a['account']))];
    },
    'http' => function (array $a) use ($app): array {
        $app->forgetScopedInstances();
        Auth::forgetGuards();
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$a['key']]
            + array_filter(['HTTP_IDEMPOTENCY_KEY' => $a['idempotency'] ?? null]);
        $response = $app->make(HttpKernel::class)->handle(Request::create($a['uri'], $a['method'], $a['body'] ?? [], [], [], $server));

        return ['status' => $response->getStatusCode(), 'body' => json_decode($response->getContent(), true)];
    },
    'callback' => function (array $a) use ($app): array {
        $app->forgetScopedInstances();
        $raw = json_encode($a['body']);
        $at = time();
        $server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_X_TIMESTAMP' => (string) $at, 'HTTP_X_SIGNATURE' => CallbackGuard::sign($raw, $a['secret'], $at)];
        $response = $app->make(HttpKernel::class)->handle(Request::create('/webhooks/payments/fake', 'POST', [], [], [], $server, $raw));

        return ['status' => $response->getStatusCode(), 'body' => json_decode($response->getContent(), true)];
    },
    // The hosted page's submit step: a refused completion is reported with its status, not as a crash.
    'complete' => fn (array $a): array => $app->make(BillingContext::class)->runAs(Account::query()->findOrFail($a['account']), false, function () use ($app, $a): array {
        try {
            $app->make(CheckoutService::class)->complete(CheckoutSession::query()->findOrFail($a['session']), ['email' => $a['email']]);

            return ['completed' => true];
        } catch (BillingException $e) {
            return ['completed' => false, 'status' => $e->status, 'code' => $e->errorCode];
        }
    }),
    'noop' => fn (): array => [],
    'advance' => fn (): array => ['exit' => Artisan::call('billing:advance')],
    // One engine step on one row, in the account's context: the exact calls billing:advance makes, minus walking every account.
    'renew' => fn (array $a): array => $app->make(BillingContext::class)->runAs(Account::query()->findOrFail($a['account']), false, fn () => $app->make(Clock::class)->engineScoped(null, function () use ($app, $a): array {
        $app->make(BillingEngine::class)->advance($a['id']);

        return [];
    })),
    'dun' => fn (array $a): array => $app->make(BillingContext::class)->runAs(Account::query()->findOrFail($a['account']), false, fn () => $app->make(Clock::class)->engineScoped(null, fn (): array => ['requested' => $app->make(DunningService::class)->process($a['id'])])),
];

$put("booted_{$index}");

for ($round = 0; $wait("round_{$round}_{$index}.json"); $round++) {
    $spec = json_decode(file_get_contents("{$dir}/round_{$round}_{$index}.json"), true);

    if ($spec['stop'] ?? false) {
        break;
    }

    $put("ready_{$round}_{$index}");
    $wait("go_{$round}");
    usleep(($spec['delay'] ?? 0) * 1000);

    try {
        $result = ['ok' => true] + $operations[$spec['op']]($spec);
    } catch (Throwable $e) {
        $result = ['ok' => false, 'exception' => $e::class, 'message' => $e->getMessage(), 'at' => $e->getFile().':'.$e->getLine()];
    }

    $put("result_{$round}_{$index}.tmp", json_encode($result));
    rename("{$dir}/result_{$round}_{$index}.tmp", "{$dir}/result_{$round}_{$index}.json");
}
