<?php

namespace Tests\Feature\Concurrency;

use RuntimeException;

/**
 * A pool of PHP processes (worker.php) that share one MySQL database and are released together (barrier), once per
 * round. The pool boots once per test class (booting the app is the slow part); a round's operations are built
 * lazily, after the previous round finished, so each round gets fresh data.
 */
trait RunsRaces
{
    private const POOL = 6;

    private static ?string $poolDir = null;

    /** @var array<int, resource> */
    private static array $pool = [];

    private static int $roundCounter = 0;

    public static function stopPool(bool $kill = false): void
    {
        if (self::$poolDir === null) {
            return;
        }

        foreach (array_keys(self::$pool) as $i) {
            self::publish('round_'.self::$roundCounter."_{$i}.json", ['stop' => true]);
        }

        foreach (self::$pool as $handle) {
            $kill && proc_terminate($handle);
            proc_close($handle);
        }

        array_map('unlink', glob(self::$poolDir.'/*') ?: []);
        @rmdir(self::$poolDir);
        self::$poolDir = null;
        self::$pool = [];
    }

    /**
     * @param  int  $processes  how many processes take part in every round (at most the pool size)
     * @param  callable(int): list<array<string, mixed>>  $prepare  creates one round's data and returns one operation per process
     * @return list<list<array<string, mixed>>> per round, every process's result (ok, exception, message, plus the operation's own keys)
     */
    protected function race(int $processes, int $rounds, callable $prepare): array
    {
        $this->startPool();
        $results = [];

        for ($round = 0; $round < $rounds; $round++) {
            $id = self::$roundCounter++;
            $operations = $prepare($round);

            foreach (array_keys(self::$pool) as $i) {
                self::publish("round_{$id}_{$i}.json", $operations[$i] ?? ['op' => 'noop']);
            }

            $this->await(fn ($i) => "ready_{$id}_{$i}");
            touch(self::$poolDir."/go_{$id}");
            $this->await(fn ($i) => "result_{$id}_{$i}.json");

            $results[$round] = array_map(fn ($i) => json_decode(file_get_contents(self::$poolDir."/result_{$id}_{$i}.json"), true), range(0, $processes - 1));
        }

        return $results;
    }

    private function startPool(): void
    {
        if (self::$poolDir !== null) {
            return;
        }

        self::$poolDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'billing_race_'.bin2hex(random_bytes(4));
        mkdir(self::$poolDir);
        $env = array_merge(getenv(), ['DB_DATABASE' => config('database.connections.mysql.database'), 'DB_CONNECTION' => 'mysql', 'BILLING_FAKE_WEBHOOK_SECRET' => self::CALLBACK_SECRET]);

        for ($i = 0; $i < self::POOL; $i++) {
            self::$pool[$i] = proc_open(
                [PHP_BINARY, __DIR__.'/worker.php', self::$poolDir, (string) $i],
                [0 => ['pipe', 'r'], 1 => ['file', self::$poolDir."/stdout_{$i}.log", 'w'], 2 => ['file', self::$poolDir."/stderr_{$i}.log", 'w']],
                $pipes,
                null,
                $env,
            );
        }

        $this->await(fn ($i) => "booted_{$i}");
    }

    /** Atomic: a worker polling for the file must never read it half written. */
    private static function publish(string $name, array $content): void
    {
        file_put_contents(self::$poolDir."/{$name}.tmp", json_encode($content));
        rename(self::$poolDir."/{$name}.tmp", self::$poolDir."/{$name}");
    }

    /** @param  callable(int): string  $file */
    private function await(callable $file, int $seconds = 90): void
    {
        $until = microtime(true) + $seconds;

        foreach (array_keys(self::$pool) as $i) {
            while (! file_exists(self::$poolDir.'/'.$file($i))) {
                clearstatcache(true);

                if (microtime(true) > $until) {
                    $errors = implode("\n", array_map('file_get_contents', glob(self::$poolDir.'/stderr_*.log') ?: []));
                    self::stopPool(kill: true);

                    throw new RuntimeException('Race worker never produced '.$file($i).". {$errors}");
                }

                usleep(1000);
            }
        }
    }
}
