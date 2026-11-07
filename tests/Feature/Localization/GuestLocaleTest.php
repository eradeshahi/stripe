<?php

namespace Tests\Feature\Localization;

use App\Billing\Enums\UserRole;
use App\Billing\Exceptions\BillingException;
use App\Filament\Exports\CustomerExporter;
use App\Http\Middleware\GuestLocale;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Notifications\Security\TeamInvitationNotification;
use App\Security\TeamInvitations;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class GuestLocaleTest extends TestCase
{
    private function owner(array $attributes = []): User
    {
        return User::create($attributes + [
            'name' => 'Tester', 'email' => 'owner@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => UserRole::Owner,
        ]);
    }

    public function test_signed_out_pages_follow_the_language_cookie_and_default_to_the_app_locale(): void
    {
        $this->get('/dashboard/login')->assertOk()->assertSee('dir="ltr"', false)->assertDontSee('dir="rtl"', false);

        foreach (['/dashboard/login', '/dashboard/password-reset/request'] as $page) {
            $this->withCookie(GuestLocale::COOKIE, 'fa')->get($page)->assertOk()->assertSee('dir="rtl"', false)->assertSee('lang="fa"', false);
        }

        $this->withCookie(GuestLocale::COOKIE, 'de')->get('/dashboard/login')->assertOk()->assertSee('dir="ltr"', false);

        config(['app.locale' => 'fa']);
        $this->get('/dashboard/login')->assertSee('dir="rtl"', false);
    }

    public function test_the_language_switch_stores_a_validated_cookie(): void
    {
        $this->post('/dashboard/language', ['locale' => 'fa'])->assertRedirect()->assertCookie(GuestLocale::COOKIE, 'fa');
        $this->post('/dashboard/language', ['locale' => 'de'])->assertStatus(422);
        $this->from('https://evil.test/x')->post('/dashboard/language', ['locale' => 'en'])->assertRedirect('/dashboard/login');

        $this->get('/dashboard/login')->assertSee('name="locale" value="fa"', false);
    }

    public function test_a_signed_in_user_keeps_the_account_language_whatever_the_cookie_says(): void
    {
        $this->billingAccount()->update(['locale' => 'en']);
        $this->actingAs($this->owner());

        $this->withCookie(GuestLocale::COOKIE, 'fa')->get('/dashboard/team')->assertOk()->assertSee('dir="ltr"', false);
    }

    public function test_the_invitation_email_is_sent_in_the_inviters_language(): void
    {
        Notification::fake();
        $this->billingAccount()->update(['locale' => 'fa']);

        $invitation = app(TeamInvitations::class)->invite($this->billingAccount(), 'new@example.com', UserRole::Admin, $this->owner());

        $this->assertSame('fa', $invitation->locale);
        Notification::assertSentTo(new AnonymousNotifiable, TeamInvitationNotification::class, function (TeamInvitationNotification $n) {
            $mail = $n->toMail(new AnonymousNotifiable);

            $this->assertSame('به '.$this->billingAccount()->name.' دعوت شدید', $mail->subject);
            $this->assertSame('en', app()->getLocale());

            return true;
        });

        $english = tap($this->owner(['email' => 'english@example.com']), fn (User $user) => $user->forceFill(['locale' => 'en'])->save());
        $second = app(TeamInvitations::class)->invite($this->billingAccount(), 'other@example.com', UserRole::Admin, $english);
        $this->assertSame('en', $second->locale);
        $this->assertSame(2, TeamInvitation::query()->count());
    }

    public function test_the_export_notification_is_written_in_the_requesting_users_language(): void
    {
        $export = (new Export)->forceFill(['total_rows' => 1235, 'successful_rows' => 1234]);
        $export->setRelation('user', tap($this->owner(), fn (User $user) => $user->forceFill(['locale' => 'fa'])->save()));

        $this->assertSame('برون‌بری مشتری شما کامل شد و ۱٬۲۳۴ سطر برون‌بری شد. ۱ سطر برون‌بری نشد.', CustomerExporter::getCompletedNotificationBody($export));

        $export->setRelation('user', tap($this->owner(['email' => 'en@example.com']), fn (User $user) => $user->forceFill(['locale' => 'en'])->save()));
        $this->assertSame('Your customer export has completed and 1,234 rows exported. 1 row failed to export.', CustomerExporter::getCompletedNotificationBody($export));
    }

    public function test_interpolated_dashboard_error_messages_are_translated_with_their_values_and_the_api_text_is_unchanged(): void
    {
        $missing = BillingException::noSuch("No such customer: ':id'", 'customer', replace: ['id' => 'cus_x']);
        $mismatch = BillingException::invalid('Customer is billed in :currency, not :requested.', 'currency', replace: ['currency' => 'usd', 'requested' => 'eur']);

        app()->setLocale('fa');
        $this->assertSame("چنین مشتری‌ای وجود ندارد: 'cus_x'", $missing->dashboardMessage());
        $this->assertSame('صورتحساب مشتری به usd صادر می‌شود، نه eur.', $mismatch->dashboardMessage());
        $this->assertSame("No such customer: 'cus_x'", $missing->getMessage());
        $this->assertSame('Customer is billed in usd, not eur.', json_decode($mismatch->render()->getContent(), true)['error']['message']);

        app()->setLocale('en');
        $this->assertSame("No such customer: 'cus_x'", $missing->dashboardMessage());
    }

    public function test_dashboard_error_messages_are_translated_but_the_api_stays_english(): void
    {
        $exception = BillingException::state('Only paused subscriptions can be resumed.');

        app()->setLocale('fa');
        $this->assertSame('فقط اشتراک‌های متوقف را می‌توان از سر گرفت.', $exception->dashboardMessage());
        $this->assertSame('Only paused subscriptions can be resumed.', $exception->getMessage());
        $this->assertSame('Something unlisted.', BillingException::invalid('Something unlisted.')->dashboardMessage());

        $response = $this->getJson('/v1/customers/cus_nope', $this->apiHeaders())->assertStatus(404);
        $this->assertSame("No such customer: 'cus_nope'", $response->json('error.message'));
        $this->assertSame($exception->getMessage(), json_decode($exception->render()->getContent(), true)['error']['message']);

        app()->setLocale('en');
        $this->assertSame($response->json(), $this->getJson('/v1/customers/cus_nope', $this->apiHeaders())->json());
    }
}
