<?php

namespace Tests\Feature\Localization;

use App\Billing\Support\JalaliDate;
use App\Billing\Support\LocalDate;
use App\Billing\Support\Locale;
use App\Billing\Support\Money;
use App\Filament\Support\Currencies;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class FormattingTest extends TestCase
{
    public function test_jalali_dates_match_the_persian_calendar(): void
    {
        $nowruz = CarbonImmutable::parse('2026-03-21 00:00:00', 'UTC');

        $this->assertSame('1405/01/01', JalaliDate::date($nowruz, 'UTC', false));
        $this->assertSame('۱۴۰۵/۰۱/۰۱', JalaliDate::date($nowruz, 'UTC', true));
        $this->assertSame('1405/01/01 00:00', JalaliDate::dateTime($nowruz, 'UTC', false));
        $this->assertSame('1 فروردین 1405', JalaliDate::format($nowruz, JalaliDate::LONG_DATE, 'UTC', false));
        $this->assertSame('1404/12/29', JalaliDate::date(CarbonImmutable::parse('2026-03-20 00:00:00', 'UTC'), 'UTC', false));
    }

    public function test_dates_follow_the_account_time_zone_and_locale(): void
    {
        $late = CarbonImmutable::parse('2026-03-20 21:00:00', 'UTC');

        $this->assertSame('Mar 20, 2026 21:00', LocalDate::dateTime($late));

        $this->billingAccount()->update(['timezone' => 'Asia/Tehran', 'persian_digits' => false]);
        $this->assertSame('Mar 21, 2026 00:30', LocalDate::dateTime($late));

        Locale::run('fa', function () use ($late): void {
            $this->assertSame('1405/01/01 00:30', LocalDate::dateTime($late));
            $this->assertSame('1405/01/01', LocalDate::format($late, 'Y/m/d'));
        });

        $this->billingAccount()->update(['persian_digits' => true]);
        Locale::run('fa', fn () => $this->assertSame('۱۴۰۵/۰۱/۰۱', LocalDate::format($late, 'Y/m/d')));
    }

    public function test_irr_is_zero_decimal_and_toman_is_display_only(): void
    {
        $this->assertSame(0, Money::digits('irr'));
        $this->assertSame(0, Money::digits('IRT'));
        $this->assertSame(1250000, Money::toMinor('1250000', 'irr'));
        $this->assertSame('1,250,000 IRR', Money::format(1250000, 'irr'));
        $this->assertSame('125,000 IRT', Money::format(125000, 'irt'), 'an amount stored in irt is already tomans');
        $this->assertSame('19.99 USD', Money::format(1999, 'usd'));
        $this->assertArrayHasKey('irr', Currencies::options());
    }

    public function test_money_in_persian_uses_persian_digits_separators_and_unit_suffix(): void
    {
        $this->assertSame('۱٬۲۵۰٬۰۰۰ ریال', Money::format(1250000, 'irr', 'fa'));
        $this->assertSame('۱۲۵٬۰۰۰ تومان', Money::format(125000, 'irt', 'fa'));
        $this->assertSame('۱٬۲۵۰٫۵', Locale::run('fa', fn () => Locale::number(1250.5, 1)));
        $this->assertSame('-۱۲٬۵۰۰ ریال', Money::format(-12500, 'irr', 'fa'));
        $this->assertSame('۱۹٫۹۹ USD', Money::format(1999, 'usd', 'fa'));

        $this->billingAccount()->update(['persian_digits' => false]);
        $this->assertSame('1,250,000 ریال', Money::format(1250000, 'irr', 'fa'));

        $this->billingAccount()->update(['irr_display' => 'irt']);
        $this->assertSame('125,000 تومان', Money::format(1250000, 'irr', 'fa'));
        $this->assertSame('125,000 IRT', Money::format(1250000, 'irr'));
        $this->assertSame('125,000.5 IRT', Money::format(1250005, 'irr'));
        $this->assertSame('125,000 IRT', Money::format(125000, 'irt'), 'the toman display never divides irt again');
    }

    public function test_locale_resolution_prefers_the_customer_then_the_account(): void
    {
        $account = $this->billingAccount();
        $account->update(['locale' => 'fa']);

        $this->assertSame('fa', Locale::forCustomer($this->makeCustomer(), $account));
        $this->assertSame('en', Locale::forCustomer($this->makeCustomer(['preferred_locales' => ['en-US', 'fa']]), $account));
        $this->assertSame('fa', Locale::forCustomer($this->makeCustomer(['preferred_locales' => ['de', 'en']]), $account));
        $this->assertSame('fa', Locale::forCustomer($this->makeCustomer(['preferred_locales' => ['fa-IR']]), $account));
    }
}
