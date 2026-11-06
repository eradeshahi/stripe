<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_links', function (Blueprint $table) {
            $table->string('currency', 3)->nullable()->after('customer_creation');
        });

        Schema::table('checkout_sessions', function (Blueprint $table) {
            $table->string('customer_creation', 20)->nullable()->after('mode');
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->boolean('guest')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('customers', fn (Blueprint $table) => $table->dropColumn('guest'));
        Schema::table('checkout_sessions', fn (Blueprint $table) => $table->dropColumn('customer_creation'));
        Schema::table('payment_links', fn (Blueprint $table) => $table->dropColumn('currency'));
    }
};
