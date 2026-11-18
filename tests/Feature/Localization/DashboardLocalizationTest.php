<?php

namespace Tests\Feature\Localization;

use App\Billing\Enums\UserRole;
use App\Billing\Support\Locale;
use App\Filament\Pages\AccountSettingsPage;
use App\Filament\Widgets\Overview\OverviewStats;
use App\Livewire\LanguagePreference;
use App\Models\User;
use Filament\Auth\Pages\EditProfile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Tests\TestCase;

class DashboardLocalizationTest extends TestCase
{
    private function signIn(UserRole $role = UserRole::Owner, ?string $locale = null): User
    {
        $user = User::create([
            'name' => 'Tester', 'email' => $role->value.'@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => $role,
        ]);
        $user->forceFill(['locale' => $locale])->save();

        $this->actingAs($user);

        return $user;
    }

    public function test_dashboard_is_english_and_left_to_right_by_default(): void
    {
        $this->signIn();

        $this->get('/dashboard')->assertOk()->assertSee('dir="ltr"', false)->assertSee('Customers')->assertSee('Product catalog');
    }

    public function test_the_account_language_applies_and_a_user_override_wins(): void
    {
        $this->billingAccount()->update(['locale' => 'fa']);
        $user = $this->signIn();

        $this->get('/dashboard')->assertOk()
            ->assertSee('dir="rtl"', false)->assertSee('lang="fa"', false)->assertSee('Vazirmatn', false)
            ->assertSee('مشتریان')->assertSee('کاتالوگ محصولات')->assertSee('نمای کلی');

        // A real request starts with fresh scoped services; Filament keeps the mounted navigation in one.
        $user->forceFill(['locale' => 'en'])->save();
        app()->forgetScopedInstances();
        $this->get('/dashboard')->assertOk()->assertSee('dir="ltr"', false)->assertSee('Customers');

        $this->billingAccount()->update(['locale' => 'en']);
        $user->forceFill(['locale' => 'fa'])->save();
        app()->forgetScopedInstances();
        $this->get('/dashboard')->assertOk()->assertSee('dir="rtl"', false);
    }

    public function test_persian_dashboard_translates_the_overview_metrics_and_tables(): void
    {
        $this->billingAccount()->update(['locale' => 'fa']);
        $this->signIn();

        Locale::run('fa', fn () => Livewire::test(OverviewStats::class)->assertSee('مشترکان فعال')->assertSee('نرخ ریزش')->assertSee('درآمد وصول‌شده'));
        $this->get('/dashboard/invoices')->assertOk()->assertSee('فاکتورها');
        $this->get('/dashboard/billing-settings')->assertOk()->assertSee('مهلت تمدید');
    }

    public function test_dates_in_dashboard_tables_are_jalali_in_persian(): void
    {
        $this->billingAccount()->update(['locale' => 'fa', 'persian_digits' => false, 'timezone' => 'Asia/Tehran']);
        $this->signIn();
        $this->travelTo('2026-03-20 21:00:00');
        $this->makeCustomer();

        $this->get('/dashboard/customers')->assertOk()->assertSee('1405/01/01 00:30');
    }

    public function test_every_dashboard_screen_renders_in_persian(): void
    {
        $this->billingAccount()->update(['locale' => 'fa']);
        $this->signIn();

        $paths = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => in_array('GET', $route->methods(), true) && str_starts_with((string) $route->getName(), 'filament.dashboard.') && ! str_contains($route->uri(), '{'))
            ->reject(fn ($route) => str_contains((string) $route->getName(), '.auth.'))
            ->map(fn ($route) => '/'.$route->uri())->unique()->values();

        $this->assertGreaterThan(15, $paths->count());

        foreach ($paths as $path) {
            $this->get($path)->assertOk()->assertSee('dir="rtl"', false);
        }
    }

    public function test_account_settings_store_language_time_zone_digits_and_toman_display(): void
    {
        $this->signIn();

        Livewire::test(AccountSettingsPage::class)
            ->assertFormSet(['locale' => 'en', 'timezone' => 'UTC', 'persian_digits' => true, 'irr_display' => 'irr'])
            ->fillForm(['locale' => 'fa', 'timezone' => 'Asia/Tehran', 'persian_digits' => false, 'irr_display' => 'irt'])
            ->call('save')
            ->assertHasNoFormErrors();

        $account = $this->billingAccount()->fresh();
        $this->assertSame(['fa', 'Asia/Tehran', false, 'irt'], [$account->locale, $account->timezone, $account->persian_digits, $account->irr_display]);

        Livewire::test(AccountSettingsPage::class)->fillForm(['timezone' => 'Mars/Phobos'])->call('save')->assertHasFormErrors(['timezone']);
    }

    public function test_only_account_owners_change_the_account_language(): void
    {
        $this->signIn(UserRole::Admin);

        $this->assertFalse(Gate::allows('account.manage'));
        Livewire::test(AccountSettingsPage::class)->fillForm(['locale' => 'fa'])->call('save');
        $this->assertSame('en', $this->billingAccount()->fresh()->locale);
    }

    public function test_a_user_stores_their_own_dashboard_language_on_the_profile_page(): void
    {
        $user = $this->signIn();

        $this->get('/dashboard/profile')->assertOk()->assertSeeLivewire(LanguagePreference::class);

        Livewire::test(LanguagePreference::class)->set('locale', 'fa')->call('save')->assertHasNoErrors();
        $this->assertSame('fa', $user->fresh()->locale);

        Livewire::test(LanguagePreference::class)->assertSet('locale', 'fa')->set('locale', '')->call('save');
        $this->assertNull($user->fresh()->locale);

        Livewire::test(LanguagePreference::class)->set('locale', 'de')->call('save')->assertHasErrors(['locale']);

        Livewire::test(EditProfile::class)->assertSeeHtml('wire:name="language-preference"')
            ->fillForm(['name' => 'Renamed'])->call('save')->assertHasNoFormErrors()
            ->assertSeeHtml('wire:name="language-preference"');
    }

    public function test_every_translation_key_used_in_the_dashboard_exists_in_the_persian_file(): void
    {
        $fa = json_decode(file_get_contents(base_path('lang/fa.json')), true);
        $missing = [];

        foreach ([app_path(), resource_path('views')] as $dir) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (! preg_match('/\.php$/', $file->getFilename())) {
                    continue;
                }

                preg_match_all('/__\(\s*(?:\'((?:[^\'\\\\]|\\\\.)*)\'|"([^"\\\\$]*)")/', file_get_contents($file->getPathname()), $found);

                foreach (array_map(fn ($single, $double) => $single !== '' ? $single : $double, $found[1], $found[2]) as $key) {
                    $key = str_replace(["\\'", '\\\\'], ["'", '\\'], $key);

                    if (! array_key_exists($key, $fa)) {
                        $missing[$key] = true;
                    }
                }
            }
        }

        $this->assertSame([], array_keys($missing), 'Add these keys to lang/fa.json');
    }
}
