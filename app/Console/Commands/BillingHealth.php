<?php

namespace App\Console\Commands;

use App\Billing\Support\HealthCheck;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('billing:health {--json : Print the report as JSON}')]
#[Description('Report scheduler, queue, webhook and dunning health; exits non-zero when unhealthy')]
class BillingHealth extends Command
{
    public function handle(HealthCheck $health): int
    {
        $report = $health->report();
        $warnings = $this->warnings();

        if ($this->option('json')) {
            $this->line((string) json_encode($warnings ? $report + ['warnings' => $warnings] : $report, JSON_PRETTY_PRINT));
        } else {
            foreach ($warnings as $warning) {
                $this->components->warn($warning);
            }

            foreach ($report['checks'] as $name => $check) {
                $details = collect($check)->except('ok')
                    ->map(fn ($value, $key) => $key.'='.(is_array($value) ? json_encode($value) : var_export($value, true)))
                    ->implode('  ');

                $this->components->twoColumnDetail($name.'  <fg=gray>'.$details.'</>', $check['ok'] ? '<fg=green>OK</>' : '<fg=red>FAIL</>');
            }
        }

        return $report['status'] === 'ok' ? self::SUCCESS : self::FAILURE;
    }

    /** @return list<string> */
    private function warnings(): array
    {
        $store = config('cache.default');

        $warnings = config("cache.stores.{$store}.driver") === 'array'
            ? ["Cache store '{$store}' is per-process: the scheduler check cannot see billing:advance runs from other processes. Use a shared store (database or redis)."]
            : [];

        return app()->isProduction() ? [...$warnings, ...$this->productionWarnings()] : $warnings;
    }

    /**
     * Settings that are fine on a laptop and unsafe on a live server.
     *
     * @return list<string>
     */
    private function productionWarnings(): array
    {
        return array_keys(array_filter([
            'APP_DEBUG is on: error pages show stack traces, queries and environment values. Set APP_DEBUG=false.' => (bool) config('app.debug'),
            'APP_URL is not https: emailed links, hosted pages and signed URLs are built on it.' => ! str_starts_with((string) config('app.url'), 'https://'),
            'SESSION_SECURE_COOKIE is off: the dashboard session cookie can travel over plain http.' => ! config('session.secure'),
            'The mailer only logs or drops mail: password resets, unlock links, invitations and security alerts are not delivered.' => in_array(config('mail.default'), ['log', 'array'], true),
            'QUEUE_CONNECTION is sync: webhooks and emails run inside the request that caused them.' => config('queue.default') === 'sync',
            'BILLING_WEBHOOK_ALLOW_PRIVATE is on: that switch is for local development.' => (bool) config('billing.webhooks.allow_private_in_test'),
        ]));
    }
}
