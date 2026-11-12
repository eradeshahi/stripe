<?php

namespace App\Filament\Pages;

use App\Billing\Services\BillingSettingsService;
use App\Billing\Support\Locale;
use App\Filament\Support\NavGroups;
use App\Filament\Support\SensitiveAction;
use App\Models\BillingSettings;
use App\Security\PasswordConfirmation;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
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
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * @property-read Schema $form
 */
class BillingSettingsPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::SETTINGS;

    protected static ?int $navigationSort = 50;

    protected static ?string $navigationLabel = 'Billing settings';

    protected static ?string $slug = 'billing-settings';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function getNavigationLabel(): string
    {
        return __('Billing settings');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Billing settings');
    }

    public function mount(): void
    {
        $this->form->fill($this->currentValues());
    }

    /** @return array<string, mixed> */
    private function currentValues(): array
    {
        $settings = BillingSettings::current();

        $emails = $settings->customerEmails();
        $requests = $emails['invoice.payment_requested'];

        return [
            ...$settings->only(BillingSettingsService::KEYS),
            'dunning_retry_days' => array_map('strval', $settings->dunning_retry_days ?? []),
            'customer_emails_enabled' => array_keys(array_filter($emails, fn (?bool $on, string $type) => $on && $type !== 'invoice.payment_requested', ARRAY_FILTER_USE_BOTH)),
            'payment_request_emails' => $requests === null ? 'auto' : ($requests ? 'all' : 'off'),
        ];
    }

    public function form(Schema $schema): Schema
    {
        $writable = Gate::allows('settings.write');

        return $schema->statePath('data')->disabled(! $writable)->components([
            Section::make(__('Renewal and grace window'))
                ->description(__('After a renewal invoice is created the subscription stays active for the grace window while payment is requested from your system.'))
                ->columns(2)->schema([
                    TextInput::make('renewal_grace_hours')->label('Grace window (hours)')->numeric()->required()->minValue(0)->maxValue(168),
                    TextInput::make('payment_request_interval_hours')->label('Payment request interval (hours)')->numeric()->required()->minValue(1)->maxValue(48)
                        ->helperText(__('How often invoice.payment_requested is sent while the invoice is open.')),
                    TextInput::make('incomplete_expiry_hours')->label('Incomplete subscription expiry (hours)')->numeric()->required()->minValue(1)->maxValue(72),
                ]),
            Section::make(__('Dunning'))
                ->description(__('Once the grace window ends the subscription is past due and payment keeps being requested on this schedule.'))
                ->columns(2)->schema([
                    TagsInput::make('dunning_retry_days')->label('Retry days after grace')->placeholder(__('Add day'))
                        ->helperText(__('Ascending day numbers, for example 1, 3, 5, 7.')),
                    TextInput::make('dunning_max_days')->label('Give up after (days)')->numeric()->required()->minValue(1)->maxValue(90),
                    Select::make('final_action')->label('Then')->required()->live()->options([
                        'cancel' => __('Cancel the subscription'),
                        'unpaid' => __('Mark the subscription unpaid'),
                        'keep_past_due' => __('Keep it past due'),
                    ]),
                    SensitiveAction::field()
                        ->visible(fn (Get $get) => $get('final_action') !== BillingSettings::current()->final_action
                            && ! app(PasswordConfirmation::class)->isRecent()),
                    Toggle::make('mark_uncollectible')->label('Mark the invoice uncollectible')->inline(false),
                ]),
            Section::make(__('Invoices'))->schema([
                TextInput::make('invoice_prefix')->maxLength(12)->placeholder(__('INV'))
                    ->helperText(__('Letters, digits and dashes. Applies to newly finalized invoices.')),
            ]),
            Section::make(__('Customer emails'))
                ->description(__('Emails sent to your customers (only those with an email address) in this mode.'))
                ->schema([
                    CheckboxList::make('customer_emails_enabled')->label('Send an email when')->options([
                        'invoice.finalized' => __('An invoice is finalized (with hosted invoice and PDF links)'),
                        'invoice.payment_failed' => __('A payment fails'),
                        'invoice.paid' => __('An invoice is paid (receipt)'),
                        'credit_note.created' => __('A credit note is issued'),
                        'customer.subscription.trial_will_end' => __('A trial ends in 3 days'),
                        'customer.subscription.deleted' => __('A subscription is canceled'),
                        'invoice.upcoming' => __('A subscription renews soon (reminder with the amount and a portal link)'),
                        'payment_method.card_expiring' => __('The card a subscription is charged to expires at the end of next month'),
                        'refund.succeeded' => __('A refund succeeds (refund receipt)'),
                    ]),
                    Select::make('renewal_reminder_days')->label('Send renewal reminders')->required()
                        ->options(collect(BillingSettings::RENEWAL_REMINDER_DAYS)->mapWithKeys(fn (int $days) => [$days => __(':days days before the renewal', ['days' => Locale::digits($days)])])->all()),
                    Select::make('payment_request_emails')->label('Payment reminders')->required()->options([
                        'auto' => __('Only for invoices sent to the customer'),
                        'all' => __('For every invoice, including merchant-collected ones'),
                        'off' => __('Never'),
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
                    Actions::make([
                        Action::make('save')->label('Save settings')->submit('save')
                            ->visible(fn () => Gate::allows('settings.write')),
                    ])->key('form-actions'),
                ]),
        ]);
    }

    public function save(): void
    {
        Gate::authorize('settings.write');

        $state = $this->form->getState();
        $state['dunning_retry_days'] = array_map('intval', $state['dunning_retry_days'] ?? []);
        $enabled = $state['customer_emails_enabled'] ?? [];
        $state['customer_emails'] = collect(BillingSettings::EMAIL_DEFAULTS)->keys()
            ->mapWithKeys(fn (string $type) => [$type => in_array($type, $enabled, true)])
            ->all();
        $state['customer_emails']['invoice.payment_requested'] = ['auto' => null, 'all' => true, 'off' => false][$state['payment_request_emails']];
        unset($state['customer_emails_enabled'], $state['payment_request_emails']);

        if (($state['final_action'] ?? null) !== BillingSettings::current()->final_action) {
            app(PasswordConfirmation::class)->ensureRecent();
        }

        try {
            app(BillingSettingsService::class)->update($state);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(
                collect($e->errors())->mapWithKeys(fn (array $messages, string $key) => ['data.'.$key => $messages])->all(),
            );
        }

        Notification::make()->success()->title(__('Settings saved'))->send();
    }
}
