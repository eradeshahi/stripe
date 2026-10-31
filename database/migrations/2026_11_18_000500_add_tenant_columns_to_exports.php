<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Export jobs run on a queue worker with no request: the account and mode they query come from this row.
    public function up(): void
    {
        Schema::table('exports', function (Blueprint $table) {
            $table->string('account_id', 40)->nullable()->index();
            $table->boolean('livemode')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('exports', function (Blueprint $table) {
            $table->dropIndex(['account_id']);
            $table->dropColumn(['account_id', 'livemode']);
        });
    }
};
