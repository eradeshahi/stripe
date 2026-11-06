<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('credit_note_lines', fn (Blueprint $table) => $table->json('pretax_credit_amounts')->nullable());
        Schema::table('credit_notes', fn (Blueprint $table) => $table->json('pretax_credit_amounts')->nullable());
        Schema::table('credit_balance_transactions', function (Blueprint $table) {
            $table->string('credit_note_id', 40)->nullable();
            $table->index('credit_note_id');
        });
    }

    public function down(): void
    {
        Schema::table('credit_balance_transactions', function (Blueprint $table) {
            $table->dropIndex(['credit_note_id']);
            $table->dropColumn('credit_note_id');
        });
        Schema::table('credit_notes', fn (Blueprint $table) => $table->dropColumn('pretax_credit_amounts'));
        Schema::table('credit_note_lines', fn (Blueprint $table) => $table->dropColumn('pretax_credit_amounts'));
    }
};
