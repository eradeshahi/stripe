<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * List pages filtered by status/type sort by id: without the filter column in the index the planner walks the
     * whole tenant partition (or every event of that type across all accounts) and filters row by row.
     */
    private const INDEXES = [
        // The engine asks "what is due" once per account and mode; the existing (status, current_period_end) index
        // spans every account, so each context would read every account's due rows.
        'subscriptions' => [
            [['account_id', 'livemode', 'status', 'id'], null],
            [['account_id', 'livemode', 'status', 'current_period_end'], 'subscriptions_tenant_status_period_end_index'],
        ],
        'invoices' => [[['account_id', 'livemode', 'status', 'id'], null]],
        'events' => [[['account_id', 'livemode', 'type', 'id'], null]],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => $indexes) {
            Schema::table($name, function (Blueprint $table) use ($indexes) {
                foreach ($indexes as [$columns, $indexName]) {
                    $table->index($columns, $indexName);
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $name => $indexes) {
            Schema::table($name, function (Blueprint $table) use ($indexes) {
                foreach ($indexes as [$columns, $indexName]) {
                    $table->dropIndex($indexName ?? $columns);
                }
            });
        }
    }
};
