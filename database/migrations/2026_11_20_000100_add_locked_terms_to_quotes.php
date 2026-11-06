<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->boolean('automatic_tax_enabled')->default(false)->after('currency');
            $table->string('automatic_tax_status', 32)->nullable()->after('automatic_tax_enabled');
            // What the totals depend on, snapshotted at finalize and honored on accept.
            $table->json('locked_terms')->nullable()->after('computed');
        });
    }

    public function down(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->dropColumn(['automatic_tax_enabled', 'automatic_tax_status', 'locked_terms']);
        });
    }
};
