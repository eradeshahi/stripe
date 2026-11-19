<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table): void {
            $table->timestamp('sandbox_schedule_from')->nullable();
        });

        // Accounts older than the reset interval would otherwise lose their test data in the first run after deploy.
        DB::table('accounts')->update(['sandbox_schedule_from' => now()]);
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table): void {
            $table->dropColumn('sandbox_schedule_from');
        });
    }
};
