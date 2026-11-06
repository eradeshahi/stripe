<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->json('total_pretax_credit_amounts')->nullable();
        });

        Schema::table('invoice_line_items', function (Blueprint $table) {
            $table->json('pretax_credit_amounts')->nullable();
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->json('billing_thresholds')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropColumn('billing_thresholds');
        });

        Schema::table('invoice_line_items', function (Blueprint $table) {
            $table->dropColumn('pretax_credit_amounts');
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('total_pretax_credit_amounts');
        });
    }
};
