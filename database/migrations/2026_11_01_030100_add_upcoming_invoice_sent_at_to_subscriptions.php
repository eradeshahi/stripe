<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('subscriptions', 'upcoming_invoice_sent_at')) {
            return;
        }

        Schema::table('subscriptions', fn (Blueprint $table) => $table->timestamp('upcoming_invoice_sent_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('subscriptions', fn (Blueprint $table) => $table->dropColumn('upcoming_invoice_sent_at'));
    }
};
