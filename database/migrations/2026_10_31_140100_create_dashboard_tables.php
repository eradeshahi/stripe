<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('current_account_id', 40)->nullable();
            $table->boolean('dashboard_livemode')->default(false);
        });

        // Extra memberships; the account on users.account_id stays the home account with users.role.
        Schema::create('account_user', function (Blueprint $table) {
            $table->id();
            $table->string('account_id', 40);
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role')->default('viewer');
            $table->timestamps();

            $table->unique(['account_id', 'user_id']);
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->foreignId('user_id')->nullable();
            $table->string('user_email')->nullable();
            $table->string('action');
            $table->string('object_type')->nullable();
            $table->string('object_id', 64)->nullable();
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['account_id', 'livemode', 'created_at']);
            $table->index(['object_type', 'object_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('account_user');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['current_account_id', 'dashboard_livemode']);
        });
    }
};
