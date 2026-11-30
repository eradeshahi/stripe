<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One counter per object, so a receiver can drop an event older than the last one it applied for that object.
        Schema::create('event_object_versions', function (Blueprint $table): void {
            $table->string('object_id', 64)->primary();
            $table->unsignedBigInteger('version');
        });

        Schema::table('events', function (Blueprint $table): void {
            $table->unsignedBigInteger('object_version')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_object_versions');
        Schema::table('events', fn (Blueprint $table) => $table->dropColumn('object_version'));
    }
};
