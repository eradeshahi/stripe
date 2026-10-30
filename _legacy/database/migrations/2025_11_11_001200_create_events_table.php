<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('events', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('event_type');
            $table->string('entity_type');
            $table->uuid('entity_id');
            $table->json('payload')->nullable();
            $table->timestampTz('occurred_at');
            $table->timestampsTz();

            $table->index('event_type');
            $table->index('entity_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('events');
    }
};

