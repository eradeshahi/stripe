<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_settings', fn (Blueprint $table) => $table->unsignedSmallInteger('renewal_reminder_days')->default(7));
        Schema::table('subscriptions', fn (Blueprint $table) => $table->timestamp('renewal_reminder_sent_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('billing_settings', fn (Blueprint $table) => $table->dropColumn('renewal_reminder_days'));
        Schema::table('subscriptions', fn (Blueprint $table) => $table->dropColumn('renewal_reminder_sent_at'));
    }
};
