<?php

namespace App\Filament\Pages;

use App\Billing\Services\TaxSettingsService;
use App\Billing\Support\Countries;
use App\Filament\Concerns\TranslatesPageLabels;
use App\Filament\Support\NavGroups;
use App\Models\TaxSettings;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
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
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * @property-read Schema $form
 */
class TaxSettingsPage extends Page
{
    use TranslatesPageLabels;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::SETTINGS;

    protected static ?int $navigationSort = 70;

    protected static ?string $navigationLabel = 'Tax settings';

    protected static ?string $slug = 'tax-settings';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public function getTitle(): string|Htmlable
    {
        return __('Tax settings');
    }

    public function mount(): void
    {
        $settings = TaxSettings::current();

        $this->form->fill([
            'tax_behavior' => $settings->default_tax_behavior,
            'address' => $settings->head_office['address'] ?? [],
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->disabled(! Gate::allows('settings.write'))->components([
            Section::make(__('Defaults'))
                ->description(__('Used by automatic tax for prices whose tax behavior is unspecified (exclusive when not set).'))
                ->schema([
                    Select::make('tax_behavior')->label('Tax behavior')->options(['exclusive' => __('Exclusive (added to the price)'), 'inclusive' => __('Inclusive (part of the price)')]),
                ]),
            Section::make(__('Head office'))->columns(2)->schema([
                TextInput::make('address.line1')->label('Address line 1')->maxLength(200),
                TextInput::make('address.line2')->label('Address line 2')->maxLength(200),
                TextInput::make('address.city')->label('City')->maxLength(100),
                TextInput::make('address.state')->label('State')->maxLength(100),
                TextInput::make('address.postal_code')->label('Postal code')->maxLength(20),
                Select::make('address.country')->label('Country (ISO code)')->options(fn () => Countries::names())->searchable(),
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
        $input = ['defaults' => ['tax_behavior' => $state['tax_behavior'] ?? null]];

        if (! empty($state['address']['country'])) {
            $input['head_office'] = ['address' => $state['address']];
        }

        try {
            app(TaxSettingsService::class)->update($input);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(
                collect($e->errors())->mapWithKeys(fn (array $messages, string $key) => ['data.'.$key => $messages])->all(),
            );
        }

        Notification::make()->success()->title(__('Tax settings saved'))->send();
    }
}
