<?php

namespace App\Filament\Pages;

use App\Billing\Services\AuditLogger;
use App\Billing\Support\BillingContext;
use App\Filament\Support\NavGroups;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * @property-read Schema $form
 */
class AccountSettingsPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::SETTINGS;

    protected static ?int $navigationSort = 15;

    protected static ?string $navigationLabel = 'Account';

    protected static ?string $slug = 'account';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return Gate::allows('account.manage');
    }

    public function getTitle(): string|Htmlable
    {
        return 'Account';
    }

    public function mount(): void
    {
        $this->form->fill(app(BillingContext::class)->account()->only(['name', 'email']));
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make('Profile')
                ->description('The name and support email appear as the sender of emails to your customers.')
                ->columns(2)->schema([
                    TextInput::make('name')->required()->maxLength(255),
                    TextInput::make('email')->label('Support email')->email()->required()->maxLength(255),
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
        $account = app(BillingContext::class)->account();
        $before = $account->only(['name', 'email']);

        $account->forceFill(['name' => trim($state['name']), 'email' => trim($state['email'])])->save();

        if ($account->wasChanged(['name', 'email'])) {
            app(AuditLogger::class)->record('account.updated', $account, $before, $account->only(['name', 'email']));
        }

        Notification::make()->success()->title('Account saved')->send();
    }
}
