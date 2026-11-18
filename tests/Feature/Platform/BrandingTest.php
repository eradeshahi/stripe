<?php

namespace Tests\Feature\Platform;

use App\Billing\Enums\UserRole;
use App\Billing\Services\BrandingImages;
use App\Billing\Support\BillingContext;
use App\Filament\Pages\AccountSettingsPage;
use App\Mail\CustomerNotificationMail;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class BrandingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(BrandingImages::DISK);
    }

    private function member(UserRole $role, ?Account $account = null): User
    {
        $account ??= $this->billingAccount();

        return User::create([
            'name' => $role->value, 'email' => $role->value.'@'.$account->id.'.test', 'password' => 'secret-pass',
            'account_id' => $account->id, 'role' => $role,
        ]);
    }

    private function webp(int $width, int $height): UploadedFile
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 200, 30, 30));
        ob_start();
        imagewebp($image);

        return UploadedFile::fake()->createWithContent('logo.webp', (string) ob_get_clean());
    }

    /** @return array<string, ?string> */
    private function brand(Account $account): array
    {
        $this->actingAs($this->member(UserRole::Owner, $account));

        Livewire::test(AccountSettingsPage::class)->fillForm([
            'icon' => UploadedFile::fake()->image('icon.png', 256, 256),
            'logo' => $this->webp(600, 200),
            'primary_color' => '#FFD600',
            'secondary_color' => '#0a7b5c',
        ])->call('save')->assertHasNoFormErrors();

        return $account->fresh()->settings['branding'];
    }

    public function test_owner_uploads_re_encoded_images_and_colors_shown_by_the_api_and_served_safely(): void
    {
        $account = $this->billingAccount();
        $branding = $this->brand($account);

        $this->assertMatchesRegularExpression(BrandingImages::NAME, $branding['icon']);
        $this->assertStringEndsWith('.png', $branding['logo']);
        $this->assertSame(['#ffd600', '#0a7b5c'], [$branding['primary_color'], $branding['secondary_color']]);
        $this->assertSame([600, 200], array_slice(getimagesizefromstring(Storage::disk(BrandingImages::DISK)->get($branding['logo'])), 0, 2));
        $this->assertSame([256, 256], array_slice(getimagesizefromstring(Storage::disk(BrandingImages::DISK)->get($branding['icon'])), 0, 2));

        $body = $this->getJson('/v1/account', $this->apiHeaders(true))->assertOk()->json('settings.branding');
        $this->assertSame(['#ffd600', '#0a7b5c'], [$body['primary_color'], $body['secondary_color']]);
        $this->assertStringEndsWith('/branding/'.$branding['logo'], $body['logo']);

        $this->get('/branding/'.$branding['logo'])->assertOk()->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get('/branding/'.str_repeat('a', 40).'.png')->assertNotFound();
        $this->get('/branding/../.env')->assertNotFound();

        $this->assertSame(1, AuditLog::query()->where('action', 'account.branding_updated')->count());
        $this->assertSame('#ffd600', Event::query()->where('type', 'account.updated')->latest('id')->first()->data['settings']['branding']['primary_color']);

        $this->actingAs($this->member(UserRole::Admin));
        Livewire::test(AccountSettingsPage::class)->fillForm(['logo' => null, 'name' => 'Renamed'])->call('save')->assertHasNoFormErrors();

        $this->assertFalse(Storage::disk(BrandingImages::DISK)->exists($branding['logo']));
        $this->assertTrue(Storage::disk(BrandingImages::DISK)->exists($branding['icon']));
        $this->assertSame(['Acme', null], [$account->fresh()->name, $account->fresh()->settings['branding']['logo']]);
    }

    public function test_svg_wrong_shapes_fake_images_and_bad_colors_are_refused(): void
    {
        $this->actingAs($this->member(UserRole::Owner));
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="200" height="200"><script>alert(1)</script></svg>';

        Livewire::test(AccountSettingsPage::class)->fillForm(['icon' => UploadedFile::fake()->createWithContent('icon.svg', $svg)])
            ->call('save')->assertHasFormErrors(['icon']);
        Livewire::test(AccountSettingsPage::class)->fillForm(['icon' => UploadedFile::fake()->createWithContent('icon.png', '<html>'.str_repeat('x', 100).'</html>')])
            ->call('save')->assertHasFormErrors(['icon']);
        Livewire::test(AccountSettingsPage::class)->fillForm(['icon' => UploadedFile::fake()->image('icon.png', 300, 128)])
            ->call('save')->assertHasFormErrors(['icon']);
        Livewire::test(AccountSettingsPage::class)->fillForm(['logo' => UploadedFile::fake()->image('logo.png', 600, 200)->size(600)])
            ->call('save')->assertHasFormErrors(['logo']);
        Livewire::test(AccountSettingsPage::class)->fillForm(['primary_color' => 'red;}body{display:none'])
            ->call('save')->assertHasFormErrors(['primary_color']);

        $this->assertArrayNotHasKey('branding', $this->billingAccount()->fresh()->settings ?? []);
        $this->assertSame([], Storage::disk(BrandingImages::DISK)->allFiles());
    }

    public function test_an_account_cannot_point_at_another_accounts_file_and_developers_cannot_open_the_page(): void
    {
        $other = $this->createAccount();
        $theirs = app(BillingContext::class)->runAs($other, false, fn () => $this->brand($other))['icon'];

        app(BillingContext::class)->activate($this->billingAccount(), false);
        $this->actingAs($this->member(UserRole::Admin));
        Livewire::test(AccountSettingsPage::class)->set('data.icon', ['x' => $theirs])->call('save')->assertHasFormErrors(['icon']);

        $this->assertArrayNotHasKey('branding', $this->billingAccount()->fresh()->settings ?? []);
        $this->assertTrue(Storage::disk(BrandingImages::DISK)->exists($theirs));

        $this->actingAs($this->member(UserRole::Developer));
        $this->get(AccountSettingsPage::getUrl())->assertForbidden();
    }

    public function test_customer_pages_pdfs_and_emails_show_the_branding_and_look_unchanged_without_it(): void
    {
        Mail::fake();
        config(['billing.sandbox.email_customers' => true]); // checks email content, not the test-mode recipient rule
        $account = $this->billingAccount();
        $customer = $this->makeCustomer();
        $h = $this->apiHeaders();
        $invoice = function () use ($customer, $h) {
            $this->postJson('/v1/invoiceitems', ['customer' => $customer->id, 'amount' => 5000, 'currency' => 'usd'], $h)->assertOk();
            $draft = $this->postJson('/v1/invoices', ['customer' => $customer->id, 'pending_invoice_items_behavior' => 'include', 'collection_method' => 'send_invoice', 'days_until_due' => 7], $h)->json();

            return $this->postJson("/v1/invoices/{$draft['id']}/finalize", [], $h)->assertOk()->json();
        };

        $plain = $invoice();
        $this->get($plain['hosted_invoice_url'])->assertOk()->assertDontSee('brand-mark')->assertDontSee('/branding/', false);
        Mail::assertSent(CustomerNotificationMail::class, fn (CustomerNotificationMail $m) => str_contains($m->render(), config('app.name')) && ! str_contains($m->render(), '/branding/'));

        $branding = $this->brand($account);
        Mail::fake();
        config(['billing.sandbox.email_customers' => true]); // checks email content, not the test-mode recipient rule
        $branded = $invoice();
        $path = parse_url($branded['hosted_invoice_url'], PHP_URL_PATH);

        $this->get($path)->assertOk()->assertSee('/branding/'.$branding['logo'], false)
            ->assertSee('.btn:not(.secondary):not(.danger) { background: #ffd600; color: #111827; }', false);

        $pdfHtml = view('hosted.pdf-invoice', ['invoice' => Invoice::query()->findOrFail($branded['id']), 'account' => $account->fresh(), 'testMode' => true, 'rates' => [], 'notes' => []])->render();
        $this->assertStringContainsString('src="data:image/png;base64,', $pdfHtml);
        $this->assertStringNotContainsString('/branding/', $pdfHtml);
        $this->get($path.'/pdf')->assertOk()->assertHeader('content-type', 'application/pdf');

        Mail::assertSent(CustomerNotificationMail::class, function (CustomerNotificationMail $mail) use ($branding) {
            $html = $mail->render();

            return str_contains($html, '/branding/'.$branding['logo']) && str_contains($html, 'background-color: #ffd600')
                && str_contains($html, 'border-top: 4px solid #0a7b5c') && str_contains($html, '© '.date('Y').' Acme.');
        });
    }
}
