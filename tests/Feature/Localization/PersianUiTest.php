<?php

namespace Tests\Feature\Localization;

use App\Billing\Enums\UserRole;
use App\Billing\Support\Locale;
use App\Filament\Support\MonthLabel;
use App\Models\User;
use App\Notifications\AccountAccessChanged;
use App\Notifications\Security\SecurityAlert;
use Tests\TestCase;

class PersianUiTest extends TestCase
{
    private function signInPersian(): User
    {
        $this->billingAccount()->update(['locale' => 'fa']);
        $user = User::create([
            'name' => 'Tester', 'email' => 'owner@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => UserRole::Owner,
        ]);
        $this->actingAs($user);

        return $user;
    }

    public function test_security_team_tax_and_reports_pages_are_translated(): void
    {
        $this->signInPersian();

        $this->get('/dashboard/security')->assertOk()
            ->assertSee('احراز هویت دومرحله‌ای')->assertSee('نشست‌های فعال')->assertSee('دستگاه‌های شناخته‌شده')
            ->assertDontSee('Active sessions')->assertDontSee('Known devices');

        $this->get('/dashboard/team')->assertOk()->assertSee('دعوت‌های در انتظار')->assertDontSee('Pending invitations');

        $this->get('/dashboard/tax-settings')->assertOk()->assertSee('تنظیمات مالیات')->assertSee('دفتر مرکزی')->assertDontSee('Head office');

        $this->get('/dashboard/reports')->assertOk()->assertSee('گزارش‌ها');
    }

    public function test_resource_navigation_and_model_labels_are_translated(): void
    {
        $this->signInPersian();

        $this->get('/dashboard/payment-links')->assertOk()->assertSee('لینک‌های پرداخت')->assertDontSee('Payment links');
        $this->get('/dashboard/quotes')->assertOk()->assertSee('پیش‌فاکتور');
        $this->get('/dashboard/features')->assertOk()->assertSee('قابلیت‌ها');
    }

    public function test_chart_month_labels_are_jalali_in_persian_and_gregorian_in_english(): void
    {
        $this->assertSame('Mar 2026', MonthLabel::of('2026-03'));

        Locale::run('fa', function () {
            $this->assertSame('اسفند ۱۴۰۴', MonthLabel::of('2026-03'));
            $this->assertSame('فروردین ۱۴۰۵', MonthLabel::of('2026-04'));
        });
    }

    public function test_security_emails_follow_the_recipients_language(): void
    {
        $user = $this->signInPersian();

        $mail = (new SecurityAlert(SecurityAlert::PASSWORD_CHANGED, '203.0.113.7'))->toMail($user);

        $this->assertSame('گذرواژه شما تغییر کرد', $mail->subject);
        $this->assertContains('نشانی IP: 203.0.113.7', $mail->introLines);
        $this->assertSame('en', app()->getLocale());

        $user->forceFill(['locale' => 'en'])->save();
        $this->assertSame('Your password was changed', (new SecurityAlert(SecurityAlert::PASSWORD_CHANGED))->toMail($user->refresh())->subject);
    }

    public function test_hosted_quote_page_follows_the_account_language(): void
    {
        $this->billingAccount()->update(['locale' => 'fa']);
        $price = $this->makePrice(['unit_amount' => 2500]);
        $headers = $this->apiHeaders();
        $id = $this->postJson('/v1/quotes', ['customer' => $this->makeCustomer()->id, 'line_items' => [['price' => $price->id, 'quantity' => 2]]], $headers)->assertOk()->json('id');
        $path = parse_url($this->postJson("/v1/quotes/{$id}/finalize", [], $headers)->assertOk()->json('hosted_quote_url'), PHP_URL_PATH);

        $this->get($path)->assertOk()->assertSee('dir="rtl"', false)->assertSee('پذیرش پیش‌فاکتور')->assertSee('دانلود PDF')->assertDontSee('Accept quote');
    }

    public function test_notification_copy_held_in_constants_is_translated(): void
    {
        $fa = json_decode(file_get_contents(base_path('lang/fa.json')), true);
        $copy = [...(new \ReflectionClass(SecurityAlert::class))->getReflectionConstant('SUBJECTS')->getValue(), ...(new \ReflectionClass(AccountAccessChanged::class))->getReflectionConstant('COPY')->getValue()];

        foreach (array_merge(...array_map('array_values', array_values($copy))) as $text) {
            $this->assertArrayHasKey($text, $fa, "Add \"{$text}\" to lang/fa.json");
        }
    }
}
