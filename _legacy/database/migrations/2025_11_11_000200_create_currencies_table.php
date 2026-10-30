<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('currencies', static function (Blueprint $table): void {
            $table->char('code', 3)->primary();
            $table->string('symbol', 8);
            $table->decimal('exchange_rate_to_default', 18, 6)->default(1);
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('currencies');
    }
};

