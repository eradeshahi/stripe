<?php

namespace App\Billing\Services;

use App\Billing\Support\BillingContext;
use App\Models\Account;
use App\Models\BillingPortalConfiguration;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Test mode is the sandbox. A reset empties every table that has account_id + livemode (found from the schema, so a
 * table added by a future module is covered without a code change) except the setup tables in billing.sandbox.keep.
 */
final class SandboxReset
{
    private const CHUNK = 1000;

    /** @var list<array{table: string, id: bool}>|null */
    private static ?array $tables = null;

    public function __construct(private BillingContext $context) {}

    /** The account's own choice when the platform still allows it, else the platform default. */
    public function interval(Account $account): string
    {
        $choice = $account->settings['sandbox_reset'] ?? null;

        return self::valid($choice) && in_array($choice, self::choices(), true)
            ? $choice
            : (self::valid($default = (string) config('billing.sandbox.reset')) ? $default : 'never');
    }

    public function nextResetAt(Account $account): ?CarbonImmutable
    {
        $interval = $this->interval($account);

        if ($interval === 'never') {
            return null;
        }

        // The schedule counts from the last reset, or from when the schedule last changed (or the feature arrived),
        // so choosing an interval never makes a reset due at once.
        $base = CarbonImmutable::instance(max($account->sandbox_reset_at, $account->sandbox_schedule_from, $account->created_at) ?? now());

        return match ($interval) {
            'daily' => $base->addDay(),
            'weekly' => $base->addWeek(),
            'monthly' => $base->addMonthNoOverflow(),
            default => $base->addDays((int) $interval),
        };
    }

    public function isDue(Account $account): bool
    {
        // The check runs hourly: due from the start of that hour, or a daily reset would come every 25 hours.
        return ($next = $this->nextResetAt($account)) !== null && $next->startOfHour()->lessThanOrEqualTo(now());
    }

    /**
     * Deletes the account's test-mode data. Returns rows deleted per table, or null while another reset of the same
     * account is running.
     *
     * @return array<string, int>|null
     */
    public function reset(Account $account): ?array
    {
        $result = Cache::lock("sandbox-reset:{$account->id}", 1800)->get(function () use ($account): array {
            $this->deleteFiles($account);
            $deleted = [];

            // A test-mode write landing mid-reset can add a child of a table already emptied, and its parent then
            // refuses to go: the pass is repeated, deletes being idempotent.
            for ($attempt = 1; ; $attempt++) {
                try {
                    foreach (self::tables() as ['table' => $table, 'id' => $hasId]) {
                        $deleted[$table] = ($deleted[$table] ?? 0) + $this->purge($table, $hasId, (string) $account->id);
                    }

                    break;
                } catch (QueryException $e) {
                    if ($attempt === 3) {
                        throw $e;
                    }
                }
            }

            $this->context->runAs($account, false, function (): void {
                $this->unlinkCatalog();
                MetricsSnapshots::bump($this->context->accountId(), false);
                app(MetricsSnapshots::class)->refresh();
            });

            $account->forceFill(['sandbox_reset_at' => now()])->save();
            $deleted = array_filter($deleted);
            Log::info('Sandbox reset', ['account' => $account->id, 'rows' => array_sum($deleted)]);

            return $deleted;
        });

        // An unavailable lock answers false, not the callback's value.
        return is_array($result) ? $result : null;
    }

    /**
     * Tables to empty, children before the parents their foreign keys point at.
     *
     * @return list<array{table: string, id: bool}>
     */
    public static function tables(): array
    {
        if (self::$tables !== null) {
            return self::$tables;
        }

        $keep = (array) config('billing.sandbox.keep', []);
        $columns = [];

        foreach (Schema::getTables() as $table) {
            $cols = Schema::getColumnListing($table['name']);

            if (in_array('account_id', $cols, true) && in_array('livemode', $cols, true) && ! in_array($table['name'], $keep, true)) {
                $columns[$table['name']] = in_array('id', $cols, true);
            }
        }

        $children = array_fill_keys(array_keys($columns), []);

        foreach (array_keys($columns) as $table) {
            foreach (Schema::getForeignKeys($table) as $key) {
                if (isset($children[$key['foreign_table']]) && $key['foreign_table'] !== $table) {
                    $children[$key['foreign_table']][] = $table;
                }
            }
        }

        $ordered = [];
        $visit = function (string $table, array $path) use (&$visit, &$ordered, $children): void {
            if (isset($ordered[$table]) || isset($path[$table])) {
                return;
            }

            foreach ($children[$table] as $child) {
                $visit($child, $path + [$table => true]);
            }

            $ordered[$table] = true;
        };

        foreach (array_keys($columns) as $table) {
            $visit($table, []);
        }

        return self::$tables = array_map(fn (string $table) => ['table' => $table, 'id' => $columns[$table]], array_keys($ordered));
    }

    /** For tests that change the schema or the keep list. */
    public static function forgetTables(): void
    {
        self::$tables = null;
    }

    /** @return list<string> */
    public static function choices(): array
    {
        return array_values(array_filter((array) config('billing.sandbox.choices', []), fn ($c) => self::valid($c)));
    }

    public static function valid(mixed $interval): bool
    {
        return in_array($interval, ['never', 'daily', 'weekly', 'monthly'], true)
            || (is_string($interval) && ctype_digit($interval) && (int) $interval >= 1 && (int) $interval <= 3650);
    }

    private function purge(string $table, bool $hasId, string $accountId): int
    {
        $rows = fn () => DB::table($table)->where('account_id', $accountId)->where('livemode', false);

        if (! $hasId) {
            return $rows()->delete();
        }

        // Chunks keep each statement short on the large log tables.
        $deleted = 0;

        while (($ids = $rows()->limit(self::CHUNK)->pluck('id')->all()) !== []) {
            $deleted += $rows()->whereIn('id', $ids)->delete();
        }

        return $deleted;
    }

    private function deleteFiles(Account $account): void
    {
        $test = fn (string $table) => DB::table($table)->where('account_id', $account->id)->where('livemode', false);

        if (Schema::hasTable('exports')) {
            foreach ($test('exports')->get(['id', 'file_disk']) as $export) {
                Storage::disk($export->file_disk)->deleteDirectory('filament_exports/'.$export->id);
            }
        }

        if (Schema::hasTable('report_runs')) {
            $paths = $test('report_runs')->whereNotNull('file_path')->pluck('file_path')->all();
            $paths === [] || Storage::disk('reports')->delete($paths);
        }
    }

    /** Kept portal configurations may name products the reset deleted: plan switching is off until products are chosen again. */
    private function unlinkCatalog(): void
    {
        BillingPortalConfiguration::query()->each(function (BillingPortalConfiguration $config): void {
            $features = $config->features ?? [];

            if (($features['subscription_update']['products'] ?? []) === []) {
                return;
            }

            $features['subscription_update']['products'] = [];
            $features['subscription_update']['enabled'] = false;
            $config->forceFill(['features' => $features])->save();
        });
    }
}
