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

        return config("cache.stores.{$store}.driver") === 'array'
            ? ["Cache store '{$store}' is per-process: the scheduler check cannot see billing:advance runs from other processes. Use a shared store (database or redis)."]
            : [];
    }
}
