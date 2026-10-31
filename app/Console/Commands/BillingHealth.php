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

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT));
        } else {
            foreach ($report['checks'] as $name => $check) {
                $details = collect($check)->except('ok')
                    ->map(fn ($value, $key) => $key.'='.(is_array($value) ? json_encode($value) : var_export($value, true)))
                    ->implode('  ');

                $this->components->twoColumnDetail($name.'  <fg=gray>'.$details.'</>', $check['ok'] ? '<fg=green>OK</>' : '<fg=red>FAIL</>');
            }
        }

        return $report['status'] === 'ok' ? self::SUCCESS : self::FAILURE;
    }
}
