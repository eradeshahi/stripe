<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            // Existing and operator-provisioned accounts keep live mode; self-service signups start locked.
            $table->boolean('live_enabled')->default(true);
            $table->boolean('self_service')->default(false);
            $table->timestamp('live_requested_at')->nullable();
            $table->timestamp('live_approved_at')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->string('suspended_reason', 500)->nullable();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_platform_admin')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_platform_admin');
        });

        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn(['live_enabled', 'self_service', 'live_requested_at', 'live_approved_at', 'suspended_at', 'suspended_reason']);
        });
    }
};
