<?php

namespace App\Filament\Pages;

use App\Billing\Services\AccountEvents;
use App\Billing\Services\AuditLogger;
use App\Billing\Services\BrandingImages;
use App\Billing\Support\BillingContext;
use App\Billing\Support\Branding;
use App\Billing\Support\Countries;
use App\Billing\Support\Locale;
use App\Billing\Support\PricingTableTheme;
use App\Filament\Support\Currencies;
use App\Filament\Support\NavGroups;
use App\Filament\Support\SensitiveAction;
use App\Http\Rules\CountryCode;
use App\Models\Account;
use App\Security\PasswordConfirmation;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use RuntimeException;
use Throwable;
use UnitEnum;

/**
 * @property-read Schema $form
 */
class AccountSettingsPage extends Page
{
    private const FIELDS = ['name', 'email', 'country', 'locale', 'timezone', 'persian_digits', 'irr_display'];

    private const COLOR = '/^#[0-9a-fA-F]{6}$/';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::SETTINGS;

    protected static ?int $navigationSort = 10;

    protected static ?string $slug = 'account';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** @var list<string> images stored by this request's uploads: the only new file names save() accepts */
    private array $uploaded = [];

    public static function getNavigationLabel(): string
    {
        return __('Account');
    }

    /** Admins open the page for Branding only; the other sections stay with the owner. */
    public static function canAccess(): bool
    {
        return Gate::allows('settings.write');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Account');
    }

    public function mount(): void
    {
        $account = app(BillingContext::class)->account();
        $this->form->fill($account->only(self::FIELDS) + [
            'default_currency' => Currencies::default(),
            'require_mfa' => (bool) ($account->settings['require_mfa'] ?? false),
            'terms_of_service_url' => $account->settings['terms_of_service_url'] ?? null,
        ] + Branding::of($account)->stored());
    }

    public function form(Schema $schema): Schema
    {
        $owner = Gate::allows('account.manage');

        return $schema->statePath('data')->components([
            Section::make(__('Profile'))->disabled(! $owner)
                ->description(__('The name and support email appear as the sender of emails to your customers.'))
                ->columns(2)->schema([
                    TextInput::make('name')->required()->maxLength(255),
                    TextInput::make('email')->label('Support email')->email()->required()->maxLength(255),
                    Select::make('country')->label('Country')->options(fn () => Countries::names())->searchable()
                        ->helperText(__('Two-letter country code (ISO 3166-1), shown by GET /v1/account.')),
                    Select::make('default_currency')->label('Default currency')->required()->options(Currencies::options()),
                    TextInput::make('terms_of_service_url')->label('Terms of service URL')->url()->maxLength(2048)->columnSpanFull()
                        ->helperText(__('Linked from checkout pages that ask customers to accept your terms of service.')),
                ]),
            Section::make(__('Language and time'))->disabled(! $owner)
                ->description(__('The default language of the dashboard, hosted pages and customer emails (customers can override it with preferred_locales), and the time zone dates are shown in.'))
                ->columns(2)->schema([
                    Select::make('locale')->label('Language')->required()->options(['en' => __('English'), 'fa' => 'فارسی']),
                    Select::make('timezone')->label('Time zone')->required()->searchable()
                        ->options(array_combine(timezone_identifiers_list(), timezone_identifiers_list())),
                    Toggle::make('persian_digits')->label('Persian digits in Persian pages')->inline(false)
                        ->helperText(__('Applies to dates, amounts and numbers when the language is Persian.')),
                    Select::make('irr_display')->label('Iranian rial amounts')->required()->options([
                        'irr' => __('Show in rials (IRR)'),
                        'irt' => __('Show in tomans (IRT = IRR / 10)'),
                    ])->helperText(__('Display only: amounts are always stored and sent through the API in rials.')),
                ]),
            Section::make(__('Security'))->disabled(! $owner)
                ->description(__('Owners and admins always need two-factor authentication.'))
                ->schema([
                    Toggle::make('require_mfa')->label('Require two-factor authentication for all members')->live()
                        ->helperText(__('Members without it are sent to set it up before they can use the dashboard.')),
                    SensitiveAction::field()
                        ->visible(fn (Get $get) => (bool) $get('require_mfa') !== $this->requiresMfa()
                            && ! app(PasswordConfirmation::class)->isRecent()),
                ]),
            Section::make(__('Branding'))
                ->description(__('Shown to your customers on hosted invoices, quotes, checkout, the customer portal, PDFs and emails, in test and live mode.'))
                ->columns(2)->schema([
                    $this->imageField('icon')->label('Icon')
                        ->helperText(__('Square, at least 128 × 128 pixels. PNG, JPG, WebP or GIF up to :size KB.', ['size' => BrandingImages::MAX_KB])),
                    $this->imageField('logo')->label('Logo')
                        ->helperText(__('Replaces the icon in page and email headers. At least 128 pixels wide, up to :size KB.', ['size' => BrandingImages::MAX_KB])),
                    ColorPicker::make('primary_color')->label('Brand color')->live()->regex(self::COLOR)
                        ->helperText(__('Buttons on your hosted pages and emails.')),
                    ColorPicker::make('secondary_color')->label('Accent color')->live()->regex(self::COLOR)
                        ->helperText(__('A thin bar above hosted pages and email headers.')),
                    View::make('filament.account.branding-preview')->columnSpanFull()
                        ->viewData(fn (Get $get) => [
                            'brand' => Branding::of(app(BillingContext::class)->account()),
                            'primary' => PricingTableTheme::color($get('primary_color')),
                            'secondary' => PricingTableTheme::color($get('secondary_color')),
                        ]),
                ]),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([Action::make('save')->label('Save account')->submit('save')])->key('form-actions'),
                ]),
        ]);
    }

    public function save(): void
    {
        Gate::authorize('settings.write');

        try {
            $this->persist($this->form->getState());
        } catch (Throwable $e) {
            $kept = Branding::of(app(BillingContext::class)->account()->fresh())->stored();

            foreach (array_diff($this->uploaded, [$kept['icon'], $kept['logo']]) as $file) {
                app(BrandingImages::class)->delete($file);
            }

            throw $e;
        }

        Notification::make()->success()->title(__('Account saved'))->send();
    }

    /** @param  array<string, mixed>  $state */
    private function persist(array $state): void
    {
        $replaced = DB::transaction(fn (): array => $this->write($state));
        app(BillingContext::class)->account()->refresh();

        foreach ($replaced as $file) {
            app(BrandingImages::class)->delete($file);
        }
    }

    /**
     * The row is re-read under a lock: a concurrent save of the other role (owner settings, admin branding) is kept.
     *
     * @param  array<string, mixed>  $state
     * @return list<string> branding files that were replaced
     */
    private function write(array $state): array
    {
        $account = Account::query()->lockForUpdate()->findOrFail(app(BillingContext::class)->account()->id);
        $owner = Gate::allows('account.manage');
        $before = $account->only(self::FIELDS);
        $events = app(AccountEvents::class);
        $snapshot = $events->snapshot($account);
        $mfaBefore = (bool) ($account->settings['require_mfa'] ?? false);
        $requireMfa = $owner ? (bool) ($state['require_mfa'] ?? false) : $mfaBefore;
        $brandingBefore = Branding::of($account)->stored();
        $branding = $this->branding($state, $brandingBefore);

        if ($owner) {
            $this->fillProfile($account, $state, $requireMfa, $mfaBefore);
        }

        $settings = $account->settings ?? [];
        unset($settings['branding']);

        if (array_filter($branding) !== []) {
            $settings['branding'] = $branding;
        }

        $account->forceFill(['settings' => $settings])->save();
        $events->updated($account, $snapshot);

        if ($account->wasChanged(self::FIELDS)) {
            app(AuditLogger::class)->record('account.updated', $account, $before, $account->only(self::FIELDS));
        }

        if ($requireMfa !== $mfaBefore) {
            app(AuditLogger::class)->record('account.mfa_requirement_changed', $account, ['require_mfa' => $mfaBefore], ['require_mfa' => $requireMfa]);
        }

        if ($branding !== $brandingBefore) {
            app(AuditLogger::class)->record('account.branding_updated', $account, $brandingBefore, $branding);
        }

        return array_values(array_filter(array_map(
            fn (string $kind) => $brandingBefore[$kind] !== $branding[$kind] ? $brandingBefore[$kind] : null,
            ['icon', 'logo'],
        )));
    }

    /** @param  array<string, mixed>  $state */
    private function fillProfile(Account $account, array $state, bool $requireMfa, bool $mfaBefore): void
    {
        $state['country'] = strtoupper(trim((string) ($state['country'] ?? '')));

        validator($state, [
            'country' => ['nullable', new CountryCode],
            'locale' => [Rule::in(Locale::SUPPORTED)],
            'timezone' => [Rule::in(timezone_identifiers_list())],
            'irr_display' => [Rule::in(['irr', 'irt'])],
            'default_currency' => [Rule::in(array_keys(Currencies::options()))],
            'terms_of_service_url' => ['nullable', 'url:http,https', 'max:2048'],
        ])->validate();

        if ($requireMfa !== $mfaBefore) {
            app(PasswordConfirmation::class)->ensureRecent();
        }

        // Only a stored or changed choice is kept; an account that never chose follows config('billing.default_currency').
        $settings = ['require_mfa' => $requireMfa, 'terms_of_service_url' => filled($state['terms_of_service_url'] ?? null) ? trim($state['terms_of_service_url']) : null] + ($account->settings ?? []);

        if (isset($settings['default_currency']) || $state['default_currency'] !== Currencies::default()) {
            $settings['default_currency'] = $state['default_currency'];
        }

        $account->forceFill([
            'name' => trim($state['name']),
            'email' => trim($state['email']),
            'country' => $state['country'] === '' ? null : $state['country'],
            'locale' => $state['locale'],
            'timezone' => $state['timezone'],
            'persian_digits' => (bool) $state['persian_digits'],
            'irr_display' => $state['irr_display'],
            'settings' => $settings,
        ]);
    }

    /**
     * Only the account's current file or one this request just stored is accepted: the submitted name is client
     * state, and taking any other would let an account point at (and later delete) another account's file.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, ?string>  $before
     * @return array{icon: ?string, logo: ?string, primary_color: ?string, secondary_color: ?string}
     */
    private function branding(array $state, array $before): array
    {
        $branding = [];

        foreach (['icon', 'logo'] as $kind) {
            $file = is_array($state[$kind] ?? null) ? (array_values($state[$kind])[0] ?? null) : ($state[$kind] ?? null);
            $file = filled($file) ? $file : null;

            if ($file !== null && $file !== $before[$kind] && ! in_array($file, $this->uploaded, true)) {
                throw ValidationException::withMessages(["data.{$kind}" => __('Upload the image again.')]);
            }

            $branding[$kind] = $file;
        }

        foreach (['primary_color', 'secondary_color'] as $key) {
            $color = filled($state[$key] ?? null) ? (string) $state[$key] : null;

            if ($color !== null && ! preg_match(self::COLOR, $color)) {
                throw ValidationException::withMessages(["data.{$key}" => __('Use a hex color such as #1d4ed8.')]);
            }

            $branding[$key] = $color === null ? null : strtolower($color);
        }

        return $branding;
    }

    private function imageField(string $kind): FileUpload
    {
        return FileUpload::make($kind)
            ->disk(BrandingImages::DISK)
            ->acceptedFileTypes(BrandingImages::MIME_TYPES)
            ->maxSize(BrandingImages::MAX_KB)
            ->rules([fn () => function (string $attribute, mixed $value, Closure $fail) use ($kind): void {
                if ($value instanceof TemporaryUploadedFile && ($problem = app(BrandingImages::class)->problem($value->getRealPath(), $kind)) !== null) {
                    $fail($problem);
                }
            }])
            ->preventFilePathTampering(allowFilePathUsing: fn (string $file): bool => $file === Branding::of(app(BillingContext::class)->account())->stored()[$kind])
            ->getUploadedFileUsing(fn (string $file): ?array => BrandingImages::valid($file)
                ? ['name' => $file, 'size' => 0, 'type' => BrandingImages::mime($file), 'url' => Branding::url($file)]
                : null)
            ->saveUploadedFileUsing(function (TemporaryUploadedFile $file) use ($kind): string {
                try {
                    return $this->uploaded[] = app(BrandingImages::class)->store($file->getRealPath(), $kind);
                } catch (RuntimeException $e) {
                    throw ValidationException::withMessages(["data.{$kind}" => $e->getMessage()]);
                }
            });
    }

    private function requiresMfa(): bool
    {
        return (bool) (app(BillingContext::class)->account()->settings['require_mfa'] ?? false);
    }
}
