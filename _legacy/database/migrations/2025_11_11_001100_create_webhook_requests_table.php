<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('webhook_requests', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('invoice_id')->nullable();
            $table->string('target_service');
            $table->string('http_method')->default('POST');
            $table->string('url');
            $table->json('payload');
            $table->json('headers')->nullable();
            $table->string('status')->default('pending');
            $table->integer('response_status_code')->nullable();
            $table->json('response_body')->nullable();
            $table->unsignedInteger('attempt')->default(0);
            $table->unsignedInteger('max_attempts')->default(5);
            $table->timestampTz('next_retry_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestampsTz();

            $table->foreign('invoice_id')->references('id')->on('invoices')->nullOnDelete();
            $table->index(['status', 'next_retry_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_requests');
    }
};

