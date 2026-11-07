<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            // Gateway values kept for reconciliation (SEP RefNum and trace number, an amount the core refused).
            $table->json('provider_details')->nullable();
            // Last time billing:payments:reconcile asked the gateway about this payment.
            $table->timestamp('reconciled_at')->nullable();
            $table->index(['status', 'created_at'], 'payments_reconcile_index');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex('payments_reconcile_index');
            $table->dropColumn(['provider_details', 'reconciled_at']);
        });
    }
};
