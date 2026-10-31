<?php

namespace Tests\Feature\Platform;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DatabasePortabilityTest extends TestCase
{
    public function test_index_and_foreign_key_names_fit_mysql_identifier_limit(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Inspects SQLite query plans and catalog tables.');
        }

        $names = array_column(DB::select("select name from sqlite_master where type = 'index' and name not like 'sqlite_%'"), 'name');

        foreach (array_column(DB::select("select name from sqlite_master where type = 'table'"), 'name') as $table) {
            foreach (DB::select("pragma foreign_key_list(\"{$table}\")") as $key) {
                $names[] = "{$table}_{$key->from}_foreign";
            }
        }

        $this->assertSame([], array_values(array_filter($names, fn (string $name) => strlen($name) > 64)));
    }
}
