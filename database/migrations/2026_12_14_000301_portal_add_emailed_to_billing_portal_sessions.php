<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_portal_sessions', function (Blueprint $table) {
            // Emailed links open on a button press, so a mail scanner fetching the link does not use it up.
            $table->boolean('emailed')->default(false)->after('secret_hash');
        });
    }

    public function down(): void
    {
        Schema::table('billing_portal_sessions', function (Blueprint $table) {
            $table->dropColumn('emailed');
        });
    }
};
