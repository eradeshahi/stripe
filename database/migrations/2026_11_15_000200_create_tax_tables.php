<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_settings', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('default_tax_behavior', 20)->nullable();
            $table->json('head_office')->nullable();
            $table->timestamps();

            $table->unique(['account_id', 'livemode']);
        });

        Schema::create('tax_registrations', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->char('country', 2);
            $table->string('state', 10)->nullable();
            $table->dateTime('active_from');
            $table->dateTime('expires_at')->nullable();
            $table->timestamps();

            $table->index(['account_id', 'livemode', 'country']);
        });

        Schema::create('tax_rules', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->char('country', 2);
            $table->string('state', 10)->nullable();
            $table->decimal('percentage', 8, 4);
            $table->string('display_name', 50);
            $table->string('tax_type', 30)->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->index(['account_id', 'livemode', 'country']);
        });

        Schema::table('tax_rates', function (Blueprint $table) {
            // Created on demand by automatic tax (one per country/state/percentage/behavior); not listed by the API.
            $table->boolean('automatic')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('tax_rates', function (Blueprint $table) {
            $table->dropColumn('automatic');
        });

        Schema::dropIfExists('tax_rules');
        Schema::dropIfExists('tax_registrations');
        Schema::dropIfExists('tax_settings');
    }
};
