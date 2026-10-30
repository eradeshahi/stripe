<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_settings', function (Blueprint $table) {
            $table->json('customer_emails')->nullable();
        });

        // One row per sent customer email; the unique event id is the dedupe guarantee.
        Schema::create('customer_notifications', function (Blueprint $table) {
            $table->id();
            $table->string('event_id', 40)->unique();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('type', 60);
            $table->string('customer_id', 40);
            $table->string('recipient');
            $table->timestamp('created_at')->nullable();

            $table->index(['account_id', 'livemode', 'customer_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_notifications');

        Schema::table('billing_settings', function (Blueprint $table) {
            $table->dropColumn('customer_emails');
        });
    }
};
