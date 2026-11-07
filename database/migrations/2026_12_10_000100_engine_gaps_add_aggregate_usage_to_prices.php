<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prices', function (Blueprint $table) {
            // Legacy metered prices (no meter): sum | last_during_period | last_ever | max; null reads as sum.
            $table->string('aggregate_usage', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('prices', function (Blueprint $table) {
            $table->dropColumn('aggregate_usage');
        });
    }
};
