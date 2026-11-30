<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_mappings', function (Blueprint $table): void {
            $table->id();
            $table->string('account_id', 40);
            $table->boolean('livemode');
            $table->string('source', 20);
            $table->string('object', 40);
            $table->string('source_id', 255);
            $table->string('local_id', 255);
            $table->timestamps();
            $table->unique(['account_id', 'livemode', 'source', 'source_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_mappings');
    }
};
