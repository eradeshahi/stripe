<?php

namespace App\Console\Commands;

use App\Console\OpenApi\SpecGenerator;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('docs:openapi {--check : Exit non-zero when docs/openapi.yaml is out of date instead of writing it}')]
#[Description('Regenerate docs/openapi.yaml from the /v1 routes, controllers, resources and resources/openapi')]
class GenerateOpenApi extends Command
{
    public function handle(SpecGenerator $generator): int
    {
        $path = base_path('docs/openapi.yaml');
        $yaml = $generator->yaml();
        $current = is_file($path) ? str_replace("\r\n", "\n", (string) file_get_contents($path)) : null;

        if ($this->option('check')) {
            if ($current === $yaml) {
                $this->components->info('docs/openapi.yaml is up to date.');

                return self::SUCCESS;
            }

            $this->components->error('docs/openapi.yaml is out of date: run `php artisan docs:openapi`.');

            return self::FAILURE;
        }

        file_put_contents($path, $yaml);
        $this->components->info('Wrote docs/openapi.yaml.');

        return self::SUCCESS;
    }
}
