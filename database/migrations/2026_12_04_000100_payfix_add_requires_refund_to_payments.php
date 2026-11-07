<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            // Set with payment.requires_refund (money collected that billing does not keep), cleared once refunded.
            $table->timestamp('requires_refund_at')->nullable();
            $table->index(['account_id', 'livemode', 'requires_refund_at'], 'payments_requires_refund_index');
        });

        // Payments flagged before this column existed, as far as their payment.requires_refund events are kept.
        DB::table('events')->where('type', 'payment.requires_refund')->orderBy('id')->select(['object_id', 'created_at'])
            ->chunk(500, function ($events): void {
                foreach ($events as $event) {
                    $payment = DB::table('payments')->where('id', $event->object_id)->whereNull('requires_refund_at')->first();
                    $details = json_decode((string) ($payment->provider_details ?? ''), true) ?: [];
                    $collected = $payment?->status === 'succeeded' ? (int) $payment->amount : (int) ($details['reported_amount'] ?? $payment?->amount ?? 0);

                    if ($payment && (int) $payment->refunded_amount < $collected) {
                        DB::table('payments')->where('id', $payment->id)->update(['requires_refund_at' => $event->created_at]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex('payments_requires_refund_index');
            $table->dropColumn('requires_refund_at');
        });
    }
};
