<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            // gateway: issued through the connection; mirrored: made at the gateway, recorded from its webhook; recorded: by the merchant.
            $table->string('issued_via', 16)->default('recorded');
        });

        // Issued and mirrored refunds were not told apart before: a refund of a Stripe or PayPal connection payment whose
        // reference has the gateway's refund id shape is treated as the gateway's; every other refund stays merchant-recorded.
        DB::table('refunds')->join('payments', 'payments.id', '=', 'refunds.payment_id')
            ->whereNotNull('payments.payment_gateway_id')->whereIn('payments.provider', ['stripe', 'paypal'])
            ->orderBy('refunds.id')->select(['refunds.id', 'refunds.reference', 'payments.provider'])
            ->chunk(500, function ($rows): void {
                $ids = $rows->filter(fn ($row) => $row->provider === 'stripe'
                    ? (bool) preg_match('/^(re|pyr)_[A-Za-z0-9]+$/', (string) $row->reference)
                    : (bool) preg_match('/^[A-Z0-9]{17}$/', (string) $row->reference))->pluck('id');

                $ids->isEmpty() || DB::table('refunds')->whereIn('id', $ids->all())->update(['issued_via' => 'gateway']);
            });
    }

    public function down(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->dropColumn('issued_via');
        });
    }
};
