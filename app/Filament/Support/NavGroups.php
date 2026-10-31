<?php

namespace App\Filament\Support;

/** Use these constants as `$navigationGroup` in resources and pages so the sidebar order stays fixed. */
final class NavGroups
{
    public const OVERVIEW = 'Overview';

    public const CUSTOMERS = 'Customers';

    public const CATALOG = 'Product catalog';

    public const BILLING = 'Billing';

    public const REPORTS = 'Reports';

    public const DEVELOPERS = 'Developers';

    public const SETTINGS = 'Settings';

    public const ORDER = [
        self::OVERVIEW,
        self::CUSTOMERS,
        self::CATALOG,
        self::BILLING,
        self::REPORTS,
        self::DEVELOPERS,
        self::SETTINGS,
    ];
}
