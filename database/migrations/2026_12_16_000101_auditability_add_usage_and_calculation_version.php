<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_line_items', function (Blueprint $table): void {
            $table->json('usage')->nullable();
        });

        Schema::table('invoice_items', function (Blueprint $table): void {
            $table->json('usage')->nullable();
        });

        Schema::table('invoices', function (Blueprint $table): void {
            $table->unsignedSmallInteger('calculation_version')->nullable();
        });

        // billing:webhooks:prune now deletes deliveries by age (their report events are kept longer).
        Schema::table('webhook_deliveries', function (Blueprint $table): void {
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::table('invoice_line_items', fn (Blueprint $table) => $table->dropColumn('usage'));
        Schema::table('invoice_items', fn (Blueprint $table) => $table->dropColumn('usage'));
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn('calculation_version'));
        Schema::table('webhook_deliveries', fn (Blueprint $table) => $table->dropIndex(['created_at']));
    }
};
