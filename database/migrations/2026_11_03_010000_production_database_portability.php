<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** SQLite ignores varchar lengths and has no TIMESTAMP range, so only MySQL/MariaDB/Postgres need this. */
    public function up(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            return;
        }

        // The API accepts longer values (or derives longer ones) than these columns were created with.
        Schema::table('customers', function (Blueprint $table) {
            $table->string('email', 512)->nullable()->change();
            $table->string('name', 256)->nullable()->change();
        });
        Schema::table('customer_notifications', fn (Blueprint $table) => $table->string('recipient', 512)->change());
        Schema::table('webhook_endpoints', fn (Blueprint $table) => $table->string('url', 2048)->change());
        Schema::table('tax_rates', fn (Blueprint $table) => $table->text('description')->nullable()->change());
        Schema::table('invoice_line_items', fn (Blueprint $table) => $table->text('description')->change());
        Schema::table('invoice_items', fn (Blueprint $table) => $table->text('description')->change());
        Schema::table('credit_note_lines', fn (Blueprint $table) => $table->text('description')->nullable()->change());
        Schema::table('meter_event_errors', fn (Blueprint $table) => $table->text('message')->change());
        Schema::table('request_logs', fn (Blueprint $table) => $table->text('path')->change());
        Schema::table('idempotency_keys', fn (Blueprint $table) => $table->text('path')->change());

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $this->timestampsToDatetime();
        }
    }

    public function down(): void
    {
        // Not reversed: shrinking the columns back could truncate data.
    }

    /** MySQL TIMESTAMP stops at 2038-01-19 and shifts with the session time zone; DATETIME does neither. */
    private function timestampsToDatetime(): void
    {
        $prefix = DB::getTablePrefix();

        foreach (Schema::getTableListing(DB::getDatabaseName(), false) as $table) {
            $table = substr($table, strlen($prefix));
            $columns = array_filter(Schema::getColumns($table), fn (array $column) => $column['type_name'] === 'timestamp');

            if ($columns === []) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($columns) {
                foreach ($columns as $column) {
                    $definition = $blueprint->dateTime($column['name'])->nullable($column['nullable']);

                    if (str_contains(strtolower((string) $column['default']), 'current_timestamp')) {
                        $definition->useCurrent();
                    }

                    $definition->change();
                }
            });
        }
    }
};
