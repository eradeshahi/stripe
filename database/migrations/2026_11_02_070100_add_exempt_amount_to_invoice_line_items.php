<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Inclusive tax taken off a tax-exempt customer's line; `amount` keeps the gross so recalculation stays idempotent. */
    public function up(): void
    {
        Schema::table('invoice_line_items', function (Blueprint $table) {
            $table->bigInteger('exempt_amount')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('invoice_line_items', function (Blueprint $table) {
            $table->dropColumn('exempt_amount');
        });
    }
};
