<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('test_clocks', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('name', 256)->nullable();
            $table->timestamp('frozen_time');
            $table->string('status', 20)->default('ready');
            $table->timestamp('advancing_to')->nullable();
            $table->timestamp('deletes_after');
            $table->timestamps();

            $table->index(['account_id', 'livemode']);
            $table->index('deletes_after');
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->string('test_clock_id', 40)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropIndex(['test_clock_id']);
            $table->dropColumn('test_clock_id');
        });

        Schema::dropIfExists('test_clocks');
    }
};
