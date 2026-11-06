<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            // payment_behavior=pending_if_incomplete: the update waits for its invoice to be paid.
            $table->json('pending_update')->nullable();
            $table->dateTime('pending_update_expires_at')->nullable();

            $table->index('pending_update_expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropIndex(['pending_update_expires_at']);
            $table->dropColumn(['pending_update', 'pending_update_expires_at']);
        });
    }
};
