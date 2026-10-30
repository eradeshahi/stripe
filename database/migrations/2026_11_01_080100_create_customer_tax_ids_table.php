<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_tax_ids', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('customer_id', 40);
            $table->string('type', 40);
            $table->string('value', 255);
            $table->char('country', 2)->nullable();
            $table->timestamps();

            $table->index(['account_id', 'livemode']);
            $table->index(['customer_id', 'id']);
            $table->foreign('customer_id')->references('id')->on('customers');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_tax_ids');
    }
};
