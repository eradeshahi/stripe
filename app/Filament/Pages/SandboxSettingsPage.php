<?php

namespace App\Filament\Pages;

use App\Billing\Services\AuditLogger;
use App\Billing\Services\SandboxReset;
use App\Billing\Support\BillingContext;
use App\Billing\Support\LocalDate;
use App\Filament\Concerns\TranslatesPageLabels;
use App\Filament\Support\NavGroups;
use App\Filament\Support\SensitiveAction;
use App\Models\Account;
use App\Security\PasswordConfirmation;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * Test mode is the sandbox: this page sets how often its data is wiped and wipes it on demand.
 *
 * @property-read Schema $form
 */
class SandboxSettingsPage extends Page
{
    use TranslatesPageLabels;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBeaker;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::SETTINGS;

    protected static ?int $navigationSort = 75;

    protected static ?string $navigationLabel = 'Sandbox';

    protected static ?string $slug = 'sandbox';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return Gate::allows('settings.write');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Sandbox');
    }

    public function mount(): void
    {
        $this->form->fill(['interval' => $this->account()->settings['sandbox_reset'] ?? 'default']);
    }

    protected function getHeaderActions(): array
    {
        return [
            SensitiveAction::protect(Action::make('resetNow'))->label('Reset sandbox now')->icon(Heroicon::OutlinedTrash)->color('danger')
                ->requiresConfirmation()->modalHeading(__('Reset sandbox now'))
                ->modalDescription(__('Deletes all test-mode customers, subscriptions, invoices, payments, catalog, events and logs of this account. Live mode is not touched. This cannot be undone.'))
                ->action(function (Action $action): void {
                    app(PasswordConfirmation::class)->ensureRecent();
                    $deleted = app(SandboxReset::class)->reset($account = $this->account());

                    if ($deleted === null) {
                        Notification::make()->warning()->title(__('A reset of this sandbox is already running.'))->send();
                        $action->halt();
                    }

                    app(AuditLogger::class)->record('sandbox.reset', $account, null, ['rows' => array_sum($deleted)]);
                    Notification::make()->success()->title(__('Sandbox reset'))
                        ->body(__(':count test-mode records deleted.', ['count' => array_sum($deleted)]))->send();
                }),
        ];
    }

    public function form(Schema $schema): Schema
    {
        $sandbox = app(SandboxReset::class);
        $default = (string) config('billing.sandbox.reset');
        $label = fn (string $interval) => match ($interval) {
            'never' => __('Never'),
            'daily' => __('Every day'),
            'weekly' => __('Every week'),
            'monthly' => __('Every month'),
            default => __('Every :days days', ['days' => $interval]),
        };

        return $schema->statePath('data')->components([
            Section::make(__('Automatic reset'))
                ->description(__('Test mode is your sandbox: it runs the same features as live mode with separate data. Its data is deleted on this schedule; API keys, webhook endpoints, payment gateways, the customer portal, billing and tax settings are kept.'))
                ->columns(2)->schema([
                    Select::make('interval')->label('Delete test data')
                        ->options(['default' => __('Platform default (:interval)', ['interval' => SandboxReset::valid($default) ? $label($default) : $label('never')])]
                            + collect(SandboxReset::choices())->mapWithKeys(fn (string $c) => [$c => $label($c)])->all())
                        ->selectablePlaceholder(false),
                    TextEntry::make('next')->label('Next reset')
                        ->state(fn () => ($next = $sandbox->nextResetAt($this->account())) ? LocalDate::format($next, 'j M Y H:i') : __('Never')),
                    TextEntry::make('last')->label('Last reset')
                        ->state(fn () => ($last = $this->account()->sandbox_reset_at) ? LocalDate::format($last, 'j M Y H:i') : '-'),
                ]),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([Actions::make([Action::make('save')->label('Save settings')->submit('save')])->key('form-actions')]),
        ]);
    }

    public function save(): void
    {
        Gate::authorize('settings.write');

        $interval = (string) ($this->form->getState()['interval'] ?? 'default');
        abort_unless($interval === 'default' || in_array($interval, SandboxReset::choices(), true), 422);

        DB::transaction(function () use ($interval): void {
            $account = Account::query()->lockForUpdate()->findOrFail($this->account()->id);
            $settings = $account->settings ?? [];
            $before = $settings['sandbox_reset'] ?? null;
            unset($settings['sandbox_reset']);

            if ($interval !== 'default') {
                $settings['sandbox_reset'] = $interval;
            }

            $changed = $before !== ($settings['sandbox_reset'] ?? null);
            // A new schedule counts from now: picking "daily" is not a way to reset at once without the password.
            $account->forceFill(['settings' => $settings] + ($changed ? ['sandbox_schedule_from' => now()] : []))->save();

            if ($changed) {
                app(AuditLogger::class)->record('sandbox.schedule_changed', $account, ['interval' => $before], ['interval' => $settings['sandbox_reset'] ?? null]);
            }
        });

        $this->account()->refresh();
        Notification::make()->success()->title(__('Settings saved'))->send();
    }

    private function account(): Account
    {
        return app(BillingContext::class)->account();
    }
}
