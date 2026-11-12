<?php

namespace App\Filament\Support;

/**
 * Use these constants as `$navigationGroup` in resources and pages so the sidebar follows Stripe's layout:
 * Home, Payments and Customers sit ungrouped at the top, then the groups in ORDER.
 */
final class NavGroups
{
    public const TOP = null;

    public const OVERVIEW = self::TOP;

    public const PAYMENTS = self::TOP;

    public const CUSTOMERS = self::TOP;

    public const CATALOG = 'Product catalog';

    public const BILLING = 'Billing';

    public const REPORTS = 'Reports';

    public const DEVELOPERS = 'Developers';

    public const SETTINGS = 'Settings';

    public const ORDER = [
        self::CATALOG,
        self::BILLING,
        self::REPORTS,
        self::DEVELOPERS,
        self::SETTINGS,
    ];
}
