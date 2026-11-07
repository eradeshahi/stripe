<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_links', function (Blueprint $table) {
            $table->unsignedInteger('completed_sessions_limit')->nullable();
            $table->unsignedInteger('completed_sessions_count')->default(0);
            $table->string('inactive_message', 500)->nullable();
            $table->json('custom_text')->nullable();
            $table->boolean('phone_number_collection')->default(false);
        });

        Schema::table('checkout_sessions', function (Blueprint $table) {
            $table->json('custom_text')->nullable();
            $table->boolean('phone_number_collection')->default(false);
        });

        DB::table('payment_links')->update(['completed_sessions_count' => DB::raw(
            "(select count(*) from checkout_sessions where checkout_sessions.payment_link_id = payment_links.id and checkout_sessions.status = 'complete')"
        )]);
    }

    public function down(): void
    {
        Schema::table('checkout_sessions', fn (Blueprint $table) => $table->dropColumn(['custom_text', 'phone_number_collection']));
        Schema::table('payment_links', fn (Blueprint $table) => $table->dropColumn([
            'completed_sessions_limit', 'completed_sessions_count', 'inactive_message', 'custom_text', 'phone_number_collection',
        ]));
    }
};
