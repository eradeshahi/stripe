<?php

namespace App\Filament\Resources\Quotes;

use App\Billing\Services\QuoteService;
use App\Billing\Support\Clock;
use App\Billing\Support\Money;
use App\Filament\Resources\Subscriptions\SubscriptionForm;
use App\Filament\Support\BillingActions;
use App\Models\Customer;
use App\Models\Price;
use App\Models\Quote;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

/** Quote actions of the dashboard: create and edit a draft, finalize, share the link, accept, cancel, PDF. */
final class QuoteActions
{
    private const WATCH = ['status', 'number', 'accepted_at', 'canceled_at', 'subscription_id', 'invoice_id'];

    /** @return list<Action> */
    public static function all(): array
    {
        return [self::edit(), self::finalize(), self::link(), self::accept(), self::revise(), self::cancel(), self::pdf()];
    }

    public static function create(): Action
    {
        return Action::make('createQuote')->label('Create quote')->icon(Heroicon::OutlinedPlus)
            ->visible(fn () => BillingActions::canWrite())
            ->modalHeading(__('Create quote'))->modalWidth('3xl')
            ->schema(fn () => self::schema(null))
            ->fillForm(fn () => self::createDefaults())
            ->action(function (array $data, Action $action): void {
                $quote = null;
                $done = BillingActions::run('quote.created', function () use ($data, &$quote): Quote {
                    return $quote = self::atClock($data['customer'], fn (QuoteService $quotes) => $quotes->create(self::payload($data)));
                }, 'Quote created');

                $done && $quote ? $action->redirect(QuoteResource::getUrl('view', ['record' => $quote])) : $action->halt();
            });
    }

    public static function edit(): Action
    {
        return Action::make('edit')->icon(Heroicon::OutlinedPencilSquare)->modalHeading(__('Edit draft quote'))->modalWidth('3xl')
            ->visible(fn (Quote $record) => BillingActions::canWrite() && $record->isDraft() && count($record->discounts ?? []) <= 1
                && ! $record->lineItems()->where('inline_price', true)->exists())
            ->schema(fn (Quote $record) => self::schema($record))
            ->fillForm(fn (Quote $record) => self::formState($record))
            ->action(fn (Quote $record, array $data) => BillingActions::run(
                'quote.updated', fn () => self::atClock($record->customer_id, fn (QuoteService $quotes) => $quotes->update($record, self::payload($data, updating: true))),
                'Quote updated', $record, ['amount_total'],
            ));
    }

    public static function finalize(): Action
    {
        return Action::make('finalize')->icon(Heroicon::OutlinedDocumentCheck)->requiresConfirmation()
            ->modalDescription(__('Prices are locked, the quote is numbered and its link becomes available to the customer.'))
            ->visible(fn (Quote $record) => BillingActions::canWrite() && $record->isDraft())
            ->action(fn (Quote $record) => BillingActions::run(
                'quote.finalized', fn () => self::atClock($record->customer_id, fn (QuoteService $quotes) => $quotes->finalize($record)), 'Quote finalized', $record, self::WATCH,
            ));
    }

    /** Quotes are not emailed: the link is what the merchant sends to the customer. */
    public static function link(): Action
    {
        return Action::make('link')->label('Send link')->icon(Heroicon::OutlinedPaperAirplane)
            ->visible(fn (Quote $record) => $record->isOpen() && $record->hostedUrl() !== null)
            ->modalHeading(__('Quote link'))->modalDescription(__('Send this link to the customer. They can read the quote, download the PDF and accept it.'))
            ->modalSubmitAction(false)->modalCancelActionLabel(__('Close'))
            ->fillForm(fn (Quote $record) => ['url' => $record->hostedUrl()])
            ->schema([TextInput::make('url')->label('Link')->readOnly()->copyable()]);
    }

    public static function accept(): Action
    {
        return Action::make('accept')->icon(Heroicon::OutlinedCheckCircle)->color('success')->requiresConfirmation()
            ->modalDescription(__('Accepts on behalf of the customer: the subscription and/or invoice is created now.'))
            ->visible(fn (Quote $record) => BillingActions::canWrite() && $record->isOpen())
            ->action(fn (Quote $record) => BillingActions::run(
                'quote.accepted', fn () => self::atClock($record->customer_id, fn (QuoteService $quotes) => $quotes->accept($record)), 'Quote accepted', $record, self::WATCH,
            ));
    }

    /** A revision is a draft copy; finalizing it cancels this quote, accepting either cancels the other. */
    public static function revise(): Action
    {
        return Action::make('revise')->icon(Heroicon::OutlinedDocumentDuplicate)->requiresConfirmation()
            ->modalDescription(__('Creates a draft revision of this quote. Finalizing the revision cancels this quote.'))
            ->visible(fn (Quote $record) => BillingActions::canWrite() && $record->isOpen())
            ->action(function (Quote $record, Action $action): void {
                $revision = null;
                $done = BillingActions::run('quote.created', function () use ($record, &$revision): Quote {
                    return $revision = self::atClock($record->customer_id, fn (QuoteService $quotes) => $quotes->create(['from_quote' => ['quote' => $record->id, 'is_revision' => true]]));
                }, 'Revision created');

                $done && $revision ? $action->redirect(QuoteResource::getUrl('view', ['record' => $revision])) : $action->halt();
            });
    }

    public static function cancel(): Action
    {
        return Action::make('cancel')->icon(Heroicon::OutlinedXCircle)->color('danger')->requiresConfirmation()
            ->visible(fn (Quote $record) => BillingActions::canWrite() && in_array($record->status, ['draft', 'open'], true))
            ->action(fn (Quote $record) => BillingActions::run(
                'quote.canceled', fn () => self::atClock($record->customer_id, fn (QuoteService $quotes) => $quotes->cancel($record)), 'Quote canceled', $record, self::WATCH,
            ));
    }

    public static function pdf(): Action
    {
        return Action::make('pdf')->label('PDF')->icon(Heroicon::OutlinedArrowDownTray)
            ->visible(fn (Quote $record) => in_array($record->status, ['open', 'accepted'], true) && $record->pdfUrl() !== null)
            ->url(fn (Quote $record) => $record->pdfUrl(), shouldOpenInNewTab: true);
    }

    /** @return list<mixed> */
    public static function schema(?Quote $quote): array
    {
        return [
            Select::make('customer')->label('Customer')->required()->searchable()->disabled($quote !== null)
                ->getSearchResultsUsing(fn (string $search) => Customer::query()
                    ->where(fn (Builder $q) => $q->whereLike('email', "%{$search}%")->orWhereLike('name', "%{$search}%"))
                    ->limit(50)->get()->mapWithKeys(fn (Customer $c) => [$c->id => self::customerLabel($c)])->all())
                ->getOptionLabelUsing(fn ($value) => ($c = Customer::query()->find($value)) ? self::customerLabel($c) : $value),
            Repeater::make('items')->label('Line items')->required()->minItems(1)->maxItems(40)->defaultItems(1)->addActionLabel(__('Add item'))->columns(2)
                ->schema([
                    Select::make('price')->label('Price')->required()->searchable()->live()->options(fn () => self::priceOptions()),
                    TextInput::make('quantity')->integer()->minValue(1)->default(1)->required()
                        ->visible(fn (Get $get) => ! self::isMetered($get('price'))),
                ]),
            Select::make('collection_method')->required()->live()
                ->options(['charge_automatically' => __('Charge automatically (merchant collects)'), 'send_invoice' => __('Send invoice')]),
            TextInput::make('days_until_due')->integer()->minValue(1)->maxValue(365)->default((int) config('billing.default_days_until_due', 7))
                ->visible(fn (Get $get) => $get('collection_method') === 'send_invoice'),
            Select::make('discount')->label('Coupon or promotion code')->searchable()->placeholder(__('None'))
                ->options(fn () => SubscriptionForm::discountOptions()),
            TextInput::make('trial_period_days')->label('Trial period (days)')->integer()->minValue(1)->maxValue(730)
                ->helperText(__('Applies to the subscription started on acceptance.')),
            Toggle::make('automatic_tax')->label('Calculate tax automatically')
                ->helperText(__('Needs a tax location on the customer when the quote is finalized.')),
            // Bounds are checked by the service at the customer's clock time.
            DateTimePicker::make('expires_at')->required(),
            TextInput::make('header')->maxLength(50),
            Textarea::make('description')->maxLength(500)->rows(2),
            Textarea::make('footer')->maxLength(500)->rows(2),
        ];
    }

    /** @return array<string, mixed> */
    /**
     * Field defaults are skipped once a form is filled, so the create form fills them itself.
     *
     * @return array<string, mixed>
     */
    public static function createDefaults(): array
    {
        return [
            'items' => [['price' => null, 'quantity' => 1]],
            'collection_method' => 'charge_automatically',
            'days_until_due' => (int) config('billing.default_days_until_due', 7),
            'expires_at' => now()->addDays(30),
        ];
    }

    private static function formState(Quote $quote): array
    {
        $discount = $quote->discounts[0] ?? null;

        return [
            'customer' => $quote->customer_id,
            'items' => $quote->lineItems()->get()->map(fn ($l) => ['price' => $l->price_id, 'quantity' => $l->quantity ?? 1])->all(),
            'collection_method' => $quote->collection_method,
            'days_until_due' => $quote->days_until_due,
            'discount' => $discount ? (isset($discount['coupon']) ? 'coupon:'.$discount['coupon'] : 'promotion_code:'.$discount['promotion_code']) : null,
            'trial_period_days' => $quote->subscription_data['trial_period_days'] ?? null,
            'automatic_tax' => (bool) $quote->automatic_tax_enabled,
            'expires_at' => $quote->expires_at,
            'header' => $quote->header,
            'description' => $quote->description,
            'footer' => $quote->footer,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function payload(array $data, bool $updating = false): array
    {
        $prices = Price::query()->whereIn('id', array_column($data['items'], 'price'))->get()->keyBy('id');
        $sendInvoice = $data['collection_method'] === 'send_invoice';
        $payload = [
            'customer' => $updating ? null : $data['customer'],
            'line_items' => array_map(fn (array $row) => array_filter([
                'price' => $row['price'],
                'quantity' => $prices->get($row['price'])?->isMetered() ? null : (int) ($row['quantity'] ?? 1),
            ], fn ($v) => $v !== null), array_values($data['items'])),
            'collection_method' => $data['collection_method'],
            'days_until_due' => $sendInvoice ? (int) ($data['days_until_due'] ?? config('billing.default_days_until_due', 7)) : null,
            'expires_at' => CarbonImmutable::parse($data['expires_at'])->getTimestamp(),
        ];

        $discount = [];

        if (filled($data['discount'] ?? null)) {
            [$kind, $id] = explode(':', $data['discount'], 2);
            $discount = [[$kind => $id]];
        }

        $payload['discounts'] = $discount;
        $trial = filled($data['trial_period_days'] ?? null) ? (int) $data['trial_period_days'] : null;
        // An edit only sets the trial: the rest of subscription_data (description, metadata) merges.
        $payload['subscription_data'] = $updating ? ['trial_period_days' => $trial] : array_filter(['trial_period_days' => $trial]);

        $payload['automatic_tax'] = ['enabled' => (bool) ($data['automatic_tax'] ?? false)];

        foreach (['header', 'description', 'footer'] as $key) {
            $payload[$key] = filled($data[$key] ?? null) ? $data[$key] : null;
        }

        return $updating ? $payload : array_filter($payload, fn ($v) => $v !== null && $v !== []);
    }

    /**
     * Runs at the customer's test clock time, as the API does, so expiry and the subscription dates follow the clock.
     *
     * @template T
     *
     * @param  callable(QuoteService): T  $fn
     * @return T
     */
    private static function atClock(?string $customerId, callable $fn): mixed
    {
        return app(Clock::class)->forCustomer($customerId, fn () => $fn(app(QuoteService::class)));
    }

    /** @return array<string, string> */
    private static function priceOptions(): array
    {
        return Price::query()->with('product')->where('active', true)->limit(300)->get()
            ->mapWithKeys(fn (Price $p) => [$p->id => self::priceLabel($p)])->all();
    }

    private static function priceLabel(Price $price): string
    {
        $amount = $price->isMetered() ? 'metered' : ($price->unit_amount !== null ? Money::format($price->unit_amount, $price->currency) : 'tiered');
        $every = $price->isRecurring() ? ' / '.$price->recurring_interval->value : ' one time';

        return trim("{$price->product->name} {$price->nickname}").' - '.$amount.$every;
    }

    private static function isMetered(?string $priceId): bool
    {
        return $priceId && (bool) Price::query()->find($priceId)?->isMetered();
    }

    private static function customerLabel(Customer $customer): string
    {
        return trim(($customer->name ?? '').' '.($customer->email ?? '')) ?: $customer->id;
    }
}
