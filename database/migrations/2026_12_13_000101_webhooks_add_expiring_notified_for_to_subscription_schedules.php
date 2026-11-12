<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_schedules', function (Blueprint $table) {
            // The end date subscription_schedule.expiring was sent for: a schedule extended later is announced again.
            $table->timestamp('expiring_notified_for')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('subscription_schedules', function (Blueprint $table) {
            $table->dropColumn('expiring_notified_for');
        });
    }
};
