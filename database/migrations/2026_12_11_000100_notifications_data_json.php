<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Filament reads `data->>'format'`; Postgres has no JSON operators on text (MySQL and SQLite cast it themselves). */
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE '.DB::getTablePrefix().'notifications ALTER COLUMN data TYPE json USING data::json');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE '.DB::getTablePrefix().'notifications ALTER COLUMN data TYPE text');
        }
    }
};
