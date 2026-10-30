<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Other modules add some of these columns too, so every column is added only when missing. */
    private const SUBSCRIPTION_COLUMNS = [
        'start_date' => 'timestamp',
        'description' => 'string',
        'default_payment_method' => 'string',
        'default_tax_rates' => 'json',
        'cancel_at' => 'timestamp',
        'cancellation_details' => 'json',
        'pause_collection_behavior' => 'string',
        'pause_collection_resumes_at' => 'timestamp',
        'trial_settings' => 'json',
        'incomplete_expires_at' => 'timestamp',
        'trial_will_end_sent_at' => 'timestamp',
    ];

    public function up(): void
    {
        $this->addMissing('subscriptions', self::SUBSCRIPTION_COLUMNS);
        $this->addMissing('subscription_items', ['tax_rates' => 'json']);
        $this->addMissing('invoice_items', ['subscription_item_id' => 'string', 'discountable' => 'boolean']);

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->index('cancel_at');
            $table->index('pause_collection_resumes_at');
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropIndex(['cancel_at']);
            $table->dropIndex(['pause_collection_resumes_at']);
        });
    }

    /** @param  array<string, string>  $columns */
    private function addMissing(string $table, array $columns): void
    {
        foreach ($columns as $name => $type) {
            if (Schema::hasColumn($table, $name)) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($name, $type): void {
                match ($type) {
                    'timestamp' => $blueprint->timestamp($name)->nullable(),
                    'json' => $blueprint->json($name)->nullable(),
                    'boolean' => $blueprint->boolean($name)->default(true),
                    default => $blueprint->string($name, $name === 'description' ? 500 : (str_ends_with($name, '_id') ? 40 : 255))->nullable(),
                };
            });
        }
    }
};
