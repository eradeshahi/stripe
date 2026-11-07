<?php

// Display text of enum-like API values (Locale::value). Anything missing falls back to lang/fa.json, then to the raw value.
return [
    'values' => [
        // invoice, subscription, payment, schedule, coupon and clock states
        'draft' => 'پیش‌نویس', 'open' => 'باز', 'paid' => 'پرداخت‌شده', 'void' => 'باطل', 'uncollectible' => 'غیرقابل وصول',
        'past due' => 'معوق', 'past_due' => 'معوق', 'incomplete' => 'ناقص', 'incomplete_expired' => 'منقضی‌شده (ناقص)',
        'trialing' => 'در دوره آزمایشی', 'active' => 'فعال', 'canceled' => 'لغوشده', 'unpaid' => 'پرداخت‌نشده', 'paused' => 'متوقف',
        'not_started' => 'شروع نشده', 'completed' => 'تکمیل‌شده', 'released' => 'آزادشده', 'pending' => 'در انتظار', 'succeeded' => 'موفق',
        'failed' => 'ناموفق', 'requires_action' => 'نیازمند اقدام', 'refunded' => 'بازپرداخت‌شده', 'partially_refunded' => 'بازپرداخت جزئی',
        'complete' => 'کامل', 'expired' => 'منقضی‌شده', 'issued' => 'صادرشده', 'ready' => 'آماده', 'advancing' => 'در حال جلو رفتن',
        'voided' => 'باطل‌شده', 'updated' => 'به‌روزرسانی', 'finalized' => 'نهایی‌سازی',
        'enabled' => 'فعال', 'disabled' => 'غیرفعال', 'delivered' => 'تحویل‌شده',
        // collection and billing reasons
        'send_invoice' => 'ارسال فاکتور', 'charge_automatically' => 'برداشت خودکار', 'manual' => 'دستی', 'subscription_create' => 'ایجاد اشتراک',
        'subscription_cycle' => 'چرخه اشتراک', 'subscription_update' => 'به‌روزرسانی اشتراک', 'subscription_threshold' => 'آستانه اشتراک',
        'upcoming' => 'پیش‌رو',
        // intervals and durations
        'day' => 'روز', 'week' => 'هفته', 'month' => 'ماه', 'year' => 'سال', 'once' => 'یک بار', 'repeating' => 'تکرارشونده', 'forever' => 'برای همیشه',
        // aggregation, usage and tax
        'sum' => 'مجموع', 'count' => 'تعداد', 'last' => 'آخرین', 'licensed' => 'مجوزی', 'metered' => 'مصرفی', 'none' => 'هیچ‌کدام',
        'exempt' => 'معاف', 'reverse' => 'مالیات معکوس', 'inclusive' => 'شامل در قیمت', 'exclusive' => 'بدون احتساب در قیمت',
        // pause and proration
        'keep_as_draft' => 'نگه‌داری به‌صورت پیش‌نویس', 'mark_uncollectible' => 'علامت‌گذاری غیرقابل وصول', 'create_prorations' => 'ایجاد محاسبه تناسبی',
        'always_invoice' => 'همیشه فاکتور صادر شود', 'cancel' => 'لغو', 'release' => 'آزادسازی',
        // credit notes and balance transactions
        'pre_payment' => 'پیش از پرداخت', 'post_payment' => 'پس از پرداخت', 'duplicate' => 'تکراری', 'fraudulent' => 'متقلبانه',
        'order_change' => 'تغییر سفارش', 'product_unsatisfactory' => 'نارضایتی از محصول', 'adjustment' => 'تعدیل', 'applied_to_invoice' => 'اعمال‌شده روی فاکتور',
        // roles and key types
        'owner' => 'مالک', 'admin' => 'مدیر', 'developer' => 'توسعه‌دهنده', 'viewer' => 'بیننده', 'secret' => 'محرمانه', 'restricted' => 'محدود',
    ],
];
