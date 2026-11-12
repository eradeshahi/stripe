<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_gateways', function (Blueprint $table) {
            // The webhook endpoint the platform created at the gateway: {status, id, error, updated}; null = manual.
            $table->json('webhook_registration')->nullable()->after('credentials');
        });
    }

    public function down(): void
    {
        Schema::table('payment_gateways', function (Blueprint $table) {
            $table->dropColumn('webhook_registration');
        });
    }
};
