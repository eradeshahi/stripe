<?php

namespace App\Console\Commands;

use App\Billing\Support\Countries;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-off clean-up of country codes saved before every input was checked against ISO 3166-1. Invoice and checkout
 * snapshots are records of what was billed and are left as they are.
 */
#[Signature('billing:countries:normalize {--fix : Write the normalized codes (without it the command only reports)}')]
#[Description('Report country codes stored before the ISO 3166-1 check; --fix uppercases them and maps known aliases (UK to GB, EL to GR)')]
class NormalizeCountryCodes extends Command
{
    private const ALIASES = ['UK' => 'GB', 'EL' => 'GR'];

    /** [table, column, path inside a JSON column or null for a plain column] */
    private const FIELDS = [
        ['accounts', 'country', null],
        ['customers', 'address', ['country']],
        ['customers', 'shipping', ['address', 'country']],
        ['payment_methods', 'billing_details', ['address', 'country']],
        ['tax_rates', 'country', null],
        ['tax_registrations', 'country', null],
        ['tax_rules', 'country', null],
        ['tax_settings', 'head_office', ['address', 'country']],
    ];

    public function handle(): int
    {
        $fix = (bool) $this->option('fix');
        $fixable = [];
        $unknown = [];

        foreach (self::FIELDS as [$table, $column, $path]) {
            $tenant = $table !== 'accounts';
            $columns = $tenant ? ['id', 'account_id', 'livemode', $column] : ['id', $column];

            DB::table($table)->whereNotNull($column)->select($columns)->orderBy('id')
                ->chunkById(500, function ($rows) use ($table, $column, $path, $tenant, $fix, &$fixable, &$unknown): void {
                    foreach ($rows as $row) {
                        $data = $path === null ? null : json_decode((string) $row->{$column}, true);
                        $stored = $path === null ? $row->{$column} : data_get($data, implode('.', $path));

                        if (! is_string($stored) || trim($stored) === '') {
                            continue;
                        }

                        $code = strtoupper(trim($stored));
                        $code = self::ALIASES[$code] ?? $code;
                        $line = [
                            $tenant ? $row->account_id : $row->id,
                            $tenant ? ($row->livemode ? 'live' : 'test') : '-',
                            $table === 'accounts' ? 'account' : $row->id,
                            $path === null ? $column : $column.'.'.implode('.', $path),
                            $stored,
                        ];

                        if (! Countries::valid($code)) {
                            $unknown[] = [...$line, 'not a country: review by hand'];

                            continue;
                        }

                        if ($code === $stored) {
                            continue;
                        }

                        $fixable[] = [...$line, $code];

                        if ($fix) {
                            $value = $path === null ? $code : json_encode(data_set($data, implode('.', $path), $code));
                            DB::table($table)->where('id', $row->id)->update([$column => $value]);
                        }
                    }
                }, 'id');
        }

        $headers = ['Account', 'Mode', 'Record', 'Field', 'Stored', $fix ? 'Saved as' : 'Would save as'];

        if ($fixable !== []) {
            $this->table($headers, $fixable);
        }

        if ($unknown !== []) {
            $this->warn(count($unknown).' stored value(s) are not ISO 3166-1 codes and were left unchanged; ask the merchant to correct them:');
            $this->table([...array_slice($headers, 0, 5), 'Action'], $unknown);
        }

        $this->info(match (true) {
            $fixable === [] => 'No country code needs normalizing.',
            $fix => count($fixable).' country code(s) normalized.',
            default => count($fixable).' country code(s) would be normalized; run again with --fix to save them.',
        });

        return self::SUCCESS;
    }
}
