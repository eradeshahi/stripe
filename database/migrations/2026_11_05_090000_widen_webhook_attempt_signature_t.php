<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Unix timestamps overflow a signed 32-bit integer (Postgres) in 2038; SQLite stores any size. */
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        Schema::table('webhook_delivery_attempts', fn (Blueprint $table) => $table->unsignedBigInteger('signature_t')->nullable()->change());
    }

    public function down(): void {}
};
