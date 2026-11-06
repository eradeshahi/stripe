<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_runs', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('report_type', 40);
            $table->json('parameters');
            $table->string('status', 12)->default('pending');
            $table->text('error')->nullable();
            $table->string('file_path')->nullable();
            $table->string('filename')->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->dateTime('succeeded_at')->nullable();
            $table->timestamps();

            $table->index(['account_id', 'livemode', 'id']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_runs');
    }
};
