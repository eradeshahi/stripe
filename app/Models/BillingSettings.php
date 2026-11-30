<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * One row per account + mode. Without a row the defaults from config/billing.php apply.
 */
#[Unguarded]
class BillingSettings extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'bset';

    public const FINAL_ACTIONS = ['cancel', 'unpaid', 'keep_past_due'];

    /** Usage that changes after an invoice is finalized: billed on the next invoice, or only recorded (UsageReconciler). */
    public const LATE_USAGE_INVOICE = 'invoice_next';

    public const LATE_USAGE_RECORD = 'record';

    /** Days before a renewal the reminder goes out (Stripe's choices). */
    public const RENEWAL_REMINDER_DAYS = [3, 7, 15, 30];

    /** Toggle defaults; null (payment requests) = only for invoices that are sent to the customer. */
    public const EMAIL_DEFAULTS = [
        'invoice.finalized' => true,
        'invoice.payment_requested' => null,
        'invoice.payment_failed' => true,
        'invoice.paid' => true,
        'credit_note.created' => true,
        'customer.subscription.trial_will_end' => true,
        'customer.subscription.deleted' => true,
        'invoice.upcoming' => false,
        'payment_method.card_expiring' => false,
        'refund.succeeded' => false,
    ];

    protected $table = 'billing_settings';

    protected function casts(): array
    {
        return [
            'renewal_grace_hours' => 'integer',
            'payment_request_interval_hours' => 'integer',
            'dunning_retry_days' => 'array',
            'dunning_max_days' => 'integer',
            'mark_uncollectible' => 'boolean',
            'access_cutoff_days' => 'integer',
            'incomplete_expiry_hours' => 'integer',
            'renewal_reminder_days' => 'integer',
            'customer_emails' => 'array',
        ];
    }

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return config('billing.collection') + ['invoice_prefix' => null, 'renewal_reminder_days' => 7, 'customer_emails' => self::EMAIL_DEFAULTS];
    }

    /** The effective settings of the active account + mode (an unsaved instance holding defaults when none were stored). */
    public static function current(): self
    {
        return self::query()->first() ?? new self(self::defaults());
    }

    public function lateUsage(): string
    {
        return $this->late_usage ?? (string) config('billing.collection.late_usage');
    }

    /** @return array<string, bool|null> */
    public function customerEmails(): array
    {
        return array_merge(self::EMAIL_DEFAULTS, array_intersect_key($this->customer_emails ?? [], self::EMAIL_DEFAULTS));
    }
}
