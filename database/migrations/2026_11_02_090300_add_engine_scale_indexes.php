<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Foreign keys are not indexed on SQLite/Postgres. Tenant-scoped lookups need the FK after (account_id, livemode),
     * or the planner keeps the tenant index and scans the partition; (account_id, livemode, id) serves list pages.
     */
    private const INDEXES = [
        'subscription_items' => [['account_id', 'livemode', 'subscription_id']],
        'invoice_line_items' => [['account_id', 'livemode', 'invoice_id']],
        'invoices' => [['account_id', 'livemode', 'subscription_id'], ['account_id', 'livemode', 'id']],
        'subscriptions' => [['account_id', 'livemode', 'customer_id']],
        'invoice_items' => [['account_id', 'livemode', 'customer_id']],
        'events' => [['account_id', 'livemode', 'id'], ['created_at']],
        'webhook_deliveries' => [['event_id']],
        'webhook_delivery_attempts' => [['webhook_delivery_id']],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => $indexes) {
            Schema::table($name, function (Blueprint $table) use ($indexes) {
                foreach ($indexes as $columns) {
                    $table->index($columns);
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $name => $indexes) {
            Schema::table($name, function (Blueprint $table) use ($indexes) {
                foreach ($indexes as $columns) {
                    $table->dropIndex($columns);
                }
            });
        }
    }
};
