<?php

namespace App\Filament\Pages;

use App\Billing\Services\AccountEvents;
use App\Billing\Services\AuditLogger;
use App\Billing\Support\BillingContext;
use App\Billing\Support\Countries;
use App\Billing\Support\Locale;
use App\Filament\Support\Currencies;
use App\Filament\Support\NavGroups;
use App\Filament\Support\SensitiveAction;
use App\Http\Rules\CountryCode;
use App\Security\PasswordConfirmation;
use BackedEnum;
use Filament\Actions\Action;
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
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use UnitEnum;

/**
 * @property-read Schema $form
 */
class AccountSettingsPage extends Page
{
    private const FIELDS = ['name', 'email', 'country', 'locale', 'timezone', 'persian_digits', 'irr_display'];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::SETTINGS;

    protected static ?int $navigationSort = 10;

    protected static ?string $slug = 'account';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function getNavigationLabel(): string
    {
        return __('Account');
    }

    public static function canAccess(): bool
    {
        return Gate::allows('account.manage');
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
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make(__('Profile'))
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
            Section::make(__('Language and time'))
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
            Section::make(__('Security'))
                ->description(__('Owners and admins always need two-factor authentication.'))
                ->schema([
                    Toggle::make('require_mfa')->label('Require two-factor authentication for all members')->live()
                        ->helperText(__('Members without it are sent to set it up before they can use the dashboard.')),
                    SensitiveAction::field()
                        ->visible(fn (Get $get) => (bool) $get('require_mfa') !== $this->requiresMfa()
                            && ! app(PasswordConfirmation::class)->isRecent()),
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
        Gate::authorize('account.manage');

        $state = $this->form->getState();

        $state['country'] = strtoupper(trim((string) ($state['country'] ?? '')));

        validator($state, [
            'country' => ['nullable', new CountryCode],
            'locale' => [Rule::in(Locale::SUPPORTED)],
            'timezone' => [Rule::in(timezone_identifiers_list())],
            'irr_display' => [Rule::in(['irr', 'irt'])],
            'default_currency' => [Rule::in(array_keys(Currencies::options()))],
            'terms_of_service_url' => ['nullable', 'url:http,https', 'max:2048'],
        ])->validate();

        $account = app(BillingContext::class)->account();
        $before = $account->only(self::FIELDS);
        $events = app(AccountEvents::class);
        $snapshot = $events->snapshot($account);
        $requireMfa = (bool) ($state['require_mfa'] ?? false);
        $mfaBefore = (bool) ($account->settings['require_mfa'] ?? false);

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
        ])->save();

        $events->updated($account, $snapshot);

        if ($account->wasChanged(self::FIELDS)) {
            app(AuditLogger::class)->record('account.updated', $account, $before, $account->only(self::FIELDS));
        }

        if ($requireMfa !== $mfaBefore) {
            app(AuditLogger::class)->record('account.mfa_requirement_changed', $account, ['require_mfa' => $mfaBefore], ['require_mfa' => $requireMfa]);
        }

        Notification::make()->success()->title(__('Account saved'))->send();
    }

    private function requiresMfa(): bool
    {
        return (bool) (app(BillingContext::class)->account()->settings['require_mfa'] ?? false);
    }
}
