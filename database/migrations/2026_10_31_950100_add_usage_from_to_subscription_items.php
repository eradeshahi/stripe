<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('subscription_items', 'usage_from')) {
            return;
        }

        Schema::table('subscription_items', fn (Blueprint $table) => $table->timestamp('usage_from')->nullable());
    }

    public function down(): void
    {
        Schema::table('subscription_items', fn (Blueprint $table) => $table->dropColumn('usage_from'));
    }
};
