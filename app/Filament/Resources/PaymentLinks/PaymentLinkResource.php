<?php

namespace App\Filament\Resources\PaymentLinks;

use App\Billing\Services\PaymentLinkService;
use App\Billing\Support\Countries;
use App\Filament\Concerns\AuthorizesByRole;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\PaymentLinks\Pages\ManagePaymentLinks;
use App\Filament\Resources\Products\PriceForm;
use App\Filament\Support\NavGroups;
use App\Filament\Support\ServiceCall;
use App\Models\PaymentLink;
use App\Models\Price;
use App\Models\TaxRate;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class PaymentLinkResource extends Resource
{
    use AuthorizesByRole;
    use TranslatesResourceLabels;

    protected static ?string $model = PaymentLink::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLink;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::BILLING;

    protected static ?int $navigationSort = 70;

    protected static ?string $navigationLabel = 'Payment links';

    /** @return list<mixed> */
    public static function createForm(): array
    {
        $redirect = fn (Get $get) => $get('after_completion_type') === 'redirect';
        $oneTimeOnly = fn (Get $get) => self::sellsOneTimeOnly((array) $get('line_items'));

        return [
            Repeater::make('line_items')->columnSpanFull()->minItems(1)->maxItems(20)->required()->columns(4)
                ->default([[]])->addActionLabel(__('Add another price'))
                ->schema([
                    Select::make('price')->required()->searchable()->live()->columnSpan(2)->options(fn () => self::priceOptions()),
                    TextInput::make('quantity')->numeric()->integer()->minValue(1)->default(1)->helperText(__('Empty for metered prices.')),
                    Toggle::make('adjustable')->label('Customer can adjust quantity')->live()->inline(false),
                    TextInput::make('minimum')->numeric()->integer()->minValue(0)->maxValue(999)->default(1)->visible(fn (Get $get) => (bool) $get('adjustable')),
                    TextInput::make('maximum')->numeric()->integer()->minValue(1)->maxValue(999)->default(10)->visible(fn (Get $get) => (bool) $get('adjustable')),
                    Select::make('tax_rates')->label('Tax rates')->multiple()->maxItems(5)->columnSpan(2)->options(fn () => self::taxRateOptions())
                        ->helperText(__('Optional. Not used together with automatic tax.')),
                ]),
            TextInput::make('currency')->length(3)->alpha()->helperText(__('Optional. Every price needs an amount in it (currency options); visitors can ask for another with ?currency=.')),
            TextInput::make('trial_period_days')->numeric()->integer()->minValue(1)->maxValue(730)->helperText(__('Free trial before the first charge.'))
                ->hidden($oneTimeOnly),
            Select::make('customer_creation')->label('Create a customer')->default('if_required')->visible($oneTimeOnly)
                ->options(['if_required' => __('Only when needed (guest checkout)'), 'always' => __('Always')]),
            Toggle::make('automatic_tax')->label('Collect tax automatically')->inline(false)
                ->helperText(__('Uses your tax registrations and rules; asks the buyer for an address.')),
            Toggle::make('allow_promotion_codes')->label('Allow promotion codes')->inline(false),
            Select::make('billing_address_collection')->options(['auto' => __('Only when needed'), 'required' => __('Always collect')])->default('auto')->required(),
            Toggle::make('phone_number_collection')->label('Collect phone number')->inline(false),
            Toggle::make('collect_shipping')->label('Collect shipping address')->live()->inline(false),
            Select::make('shipping_countries')->label('Countries you ship to')->multiple()->searchable()->options(fn () => Countries::names())
                ->visible(fn (Get $get) => (bool) $get('collect_shipping'))->required(fn (Get $get) => (bool) $get('collect_shipping')),
            Textarea::make('custom_text_shipping_address')->label('Text next to the shipping address')->maxLength(1200)->rows(2)->columnSpanFull()
                ->visible(fn (Get $get) => (bool) $get('collect_shipping')),
            Toggle::make('require_terms')->label('Require customers to accept your terms of service')->live()->inline(false)->columnSpanFull()
                ->helperText(__('Links to the terms of service URL in Settings > Account; or write your own agreement text below.')),
            Textarea::make('custom_text_terms')->label('Terms of service agreement text')->maxLength(1200)->rows(2)->columnSpanFull()
                ->visible(fn (Get $get) => (bool) $get('require_terms')),
            TextInput::make('completed_sessions_limit')->label('Stop after this many completed sessions')->numeric()->integer()->minValue(1)->maxValue(100000000)
                ->helperText(__('Optional. Once reached, the link shows its inactive message.')),
            Textarea::make('inactive_message')->label('Message when the link is inactive')->maxLength(500)->rows(2)->columnSpanFull(),
            Textarea::make('custom_text_submit')->label('Text next to the pay button')->maxLength(1200)->rows(2)->columnSpanFull(),
            Textarea::make('custom_text_after_submit')->label('Text below the pay button')->maxLength(1200)->rows(2)->columnSpanFull(),
            Select::make('after_completion_type')->label('After payment')->live()->required()->default('hosted_confirmation')
                ->options(['hosted_confirmation' => __('Show a confirmation page'), 'redirect' => __('Redirect to your website')]),
            TextInput::make('redirect_url')->label('Redirect URL')->url()->maxLength(2048)->visible($redirect)->required($redirect),
            Textarea::make('custom_message')->label('Confirmation message')->maxLength(500)->rows(2)
                ->visible(fn (Get $get) => $get('after_completion_type') !== 'redirect')->columnSpanFull(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function createPayload(array $data): array
    {
        $meteredIds = Price::query()->whereIn('id', array_column($data['line_items'], 'price'))->get()->filter->isMetered()->pluck('id')->all();

        $lines = array_map(fn (array $line) => array_filter([
            'price' => $line['price'],
            'quantity' => in_array($line['price'], $meteredIds, true) ? null : ($line['quantity'] ?? 1),
            'adjustable_quantity' => ! empty($line['adjustable']) ? ['enabled' => true, 'minimum' => $line['minimum'] ?? 1, 'maximum' => $line['maximum'] ?? 10] : null,
            'tax_rates' => array_values($line['tax_rates'] ?? []) ?: null,
        ], fn ($v) => $v !== null), $data['line_items']);
        $shipping = ! empty($data['collect_shipping']);
        $terms = ! empty($data['require_terms']);

        $oneTimeOnly = self::sellsOneTimeOnly($data['line_items']);

        return array_filter([
            'line_items' => $lines,
            'automatic_tax' => ! empty($data['automatic_tax']) ? ['enabled' => true] : null,
            'customer_creation' => $oneTimeOnly ? ($data['customer_creation'] ?? 'if_required') : null,
            'allow_promotion_codes' => ! empty($data['allow_promotion_codes']),
            'billing_address_collection' => $data['billing_address_collection'] ?? 'auto',
            'phone_number_collection' => ! empty($data['phone_number_collection']) ? ['enabled' => true] : null,
            'shipping_address_collection' => $shipping ? ['allowed_countries' => array_values($data['shipping_countries'] ?? [])] : null,
            'consent_collection' => $terms ? ['terms_of_service' => 'required'] : null,
            'restrictions' => filled($data['completed_sessions_limit'] ?? null) ? ['completed_sessions' => ['limit' => (int) $data['completed_sessions_limit']]] : null,
            'inactive_message' => filled($data['inactive_message'] ?? null) ? $data['inactive_message'] : null,
            'custom_text' => array_filter([
                'submit' => filled($data['custom_text_submit'] ?? null) ? ['message' => $data['custom_text_submit']] : null,
                'after_submit' => filled($data['custom_text_after_submit'] ?? null) ? ['message' => $data['custom_text_after_submit']] : null,
                'shipping_address' => $shipping && filled($data['custom_text_shipping_address'] ?? null) ? ['message' => $data['custom_text_shipping_address']] : null,
                'terms_of_service_acceptance' => $terms && filled($data['custom_text_terms'] ?? null) ? ['message' => $data['custom_text_terms']] : null,
            ]) ?: null,
            'currency' => filled($data['currency'] ?? null) ? $data['currency'] : null,
            'subscription_data' => ! $oneTimeOnly && filled($data['trial_period_days'] ?? null) ? ['trial_period_days' => (int) $data['trial_period_days']] : null,
            'after_completion' => ($data['after_completion_type'] ?? '') === 'redirect'
                ? ['type' => 'redirect', 'redirect' => ['url' => $data['redirect_url']]]
                : ['type' => 'hosted_confirmation', 'hosted_confirmation' => ['custom_message' => filled($data['custom_message'] ?? null) ? $data['custom_message'] : null]],
        ], fn ($v) => $v !== null);
    }

    /** @param  array<int|string, mixed>  $lines  the form's line_items rows */
    private static function sellsOneTimeOnly(array $lines): bool
    {
        $ids = array_filter(array_column($lines, 'price'));

        return $ids !== [] && ! Price::query()->whereIn('id', $ids)->where('type', 'recurring')->exists();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('items.price.product'))
            ->columns([
                TextColumn::make('url')->label('Link')->state(fn (PaymentLink $l) => $l->url())->copyable()->copyMessage(__('Link copied'))->limit(60),
                TextColumn::make('items')->label('Prices')->state(fn (PaymentLink $l) => $l->items->map(
                    fn ($i) => ($i->price?->product?->name ?? '-').' '.($i->price ? PriceForm::describe($i->price) : '').($i->quantity > 1 ? " x {$i->quantity}" : '')
                )->implode(', '))->wrap(),
                TextColumn::make('active')->label('Status')->badge()->formatStateUsing(fn ($state) => __($state))->state(fn (PaymentLink $l) => ! $l->active ? 'Inactive' : ($l->limitReached() ? 'Limit reached' : 'Active'))
                    ->color(fn (string $state) => $state === 'Active' ? 'success' : 'gray'),
                TextColumn::make('completed')->label('Completed sessions')
                    ->state(fn (PaymentLink $l) => $l->completed_sessions_count.($l->completed_sessions_limit !== null ? ' / '.$l->completed_sessions_limit : '')),
                TextColumn::make('trial')->state(fn (PaymentLink $l) => ($d = $l->subscription_data['trial_period_days'] ?? null) ? "{$d}-day trial" : null)->placeholder('-'),
                TextColumn::make('id')->label('ID')->copyable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->dateTime()->sortable(),
            ])
            ->filters([
                TernaryFilter::make('active')->label('Status')->trueLabel(__('Active'))->falseLabel(__('Inactive'))->default(true)
                    ->queries(
                        true: fn (Builder $q) => $q->where('active', true),
                        false: fn (Builder $q) => $q->where('active', false),
                        blank: fn (Builder $q) => $q,
                    ),
            ])
            ->recordActions([
                Action::make('open')->icon(Heroicon::OutlinedArrowTopRightOnSquare)->color('gray')
                    ->url(fn (PaymentLink $record) => $record->url(), shouldOpenInNewTab: true),
                Action::make('deactivate')->icon(Heroicon::OutlinedPauseCircle)->color('gray')->requiresConfirmation()
                    ->modalDescription(__('Visitors will see a "no longer available" page. Sessions already opened keep working.'))
                    ->visible(fn (PaymentLink $record) => Gate::allows('billing.write') && $record->active)
                    ->action(fn (PaymentLink $record, Action $action) => ServiceCall::run(
                        $action, fn () => app(PaymentLinkService::class)->update($record, ['active' => false]), 'Payment link deactivated',
                    )),
                Action::make('change_limit')->label('Change limit')->icon(Heroicon::OutlinedAdjustmentsHorizontal)->color('gray')
                    ->visible(fn (PaymentLink $record) => Gate::allows('billing.write'))
                    ->fillForm(fn (PaymentLink $record) => ['limit' => $record->completed_sessions_limit])
                    ->schema([TextInput::make('limit')->label('Stop after this many completed sessions')->numeric()->integer()->minValue(1)->maxValue(100000000)
                        ->helperText(__('Leave empty to remove the limit. Raising it reopens a link that reached it.'))])
                    ->action(fn (array $data, PaymentLink $record, Action $action) => ServiceCall::run(
                        $action,
                        fn () => app(PaymentLinkService::class)->update($record, ['restrictions' => ['completed_sessions' => ['limit' => filled($data['limit'] ?? null) ? (int) $data['limit'] : null]]]),
                        'Payment link updated',
                    )),
                Action::make('activate')->icon(Heroicon::OutlinedPlayCircle)->color('gray')
                    ->visible(fn (PaymentLink $record) => Gate::allows('billing.write') && ! $record->active)
                    ->action(fn (PaymentLink $record, Action $action) => ServiceCall::run(
                        $action, fn () => app(PaymentLinkService::class)->update($record, ['active' => true]), 'Payment link activated',
                    )),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManagePaymentLinks::route('/')];
    }

    /** @return array<string, string> */
    private static function taxRateOptions(): array
    {
        return TaxRate::query()->where('active', true)->limit(100)->get()
            ->mapWithKeys(fn (TaxRate $t) => [$t->id => $t->display_name.' ('.rtrim(rtrim((string) $t->percentage, '0'), '.').'%'.($t->inclusive ? ', '.__('inclusive') : '').')'])->all();
    }

    /** @return array<string, string> */
    private static function priceOptions(): array
    {
        return Price::query()->with('product')->where('active', true)
            ->whereHas('product', fn (Builder $q) => $q->where('active', true))
            ->latest('id')->limit(300)->get()
            ->mapWithKeys(fn (Price $p) => [$p->id => $p->product->name.' - '.PriceForm::describe($p)])->all();
    }
}
