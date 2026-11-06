<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->string('locale', 5)->default('en');
            $table->string('timezone', 64)->default('UTC');
            $table->boolean('persian_digits')->default(true);
            $table->string('irr_display', 3)->default('irr');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('locale', 5)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('locale');
        });

        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn(['locale', 'timezone', 'persian_digits', 'irr_display']);
        });
    }
};
