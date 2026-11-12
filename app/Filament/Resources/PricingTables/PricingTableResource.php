<?php

namespace App\Filament\Resources\PricingTables;

use App\Billing\Services\PricingTableService;
use App\Filament\Concerns\AuthorizesByRole;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\PricingTables\Pages\CreatePricingTable;
use App\Filament\Resources\PricingTables\Pages\EditPricingTable;
use App\Filament\Resources\PricingTables\Pages\ListPricingTables;
use App\Filament\Resources\PricingTables\Pages\ViewPricingTable;
use App\Filament\Resources\Products\PriceForm;
use App\Filament\Support\NavGroups;
use App\Models\Price;
use App\Models\PricingTable;
use App\Models\Product;
use BackedEnum;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class PricingTableResource extends Resource
{
    use AuthorizesByRole;
    use TranslatesResourceLabels;

    protected static ?string $model = PricingTable::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTableCells;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::BILLING;

    protected static ?int $navigationSort = 80;

    protected static ?string $navigationLabel = 'Pricing tables';

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextInput::make('name')->required()->maxLength(200),
            Toggle::make('active')->default(true)->inline(false),
            Toggle::make('allow_promotion_codes')->label('Allow promotion codes')->inline(false),
            TagsInput::make('allowed_origins')->label('Websites allowed to embed this table')->placeholder('https://www.example.com')
                ->helperText(__('Origins without a path, up to :max. A leading *. allows subdomains. Empty: only this dashboard can frame it.', ['max' => PricingTableService::MAX_ORIGINS]))
                ->columnSpanFull(),
            ColorPicker::make('primary_color')->label('Button and highlight color')->regex('/^#[0-9a-fA-F]{6}$/')
                ->helperText(__('Optional. Replaces the default blue in light and dark mode.')),
            ColorPicker::make('background_color')->label('Background color')->regex('/^#[0-9a-fA-F]{6}$/')
                ->helperText(__('Optional. Text colors adapt to it; the page then ignores dark mode.')),
            Repeater::make('columns')->label('Products')->columnSpanFull()->required()->minItems(1)->maxItems(PricingTableService::MAX_COLUMNS)
                ->default([[]])->addActionLabel(__('Add product'))->columns(2)->collapsible()
                ->itemLabel(fn (array $state) => ($state['product'] ?? null) ? Product::query()->find($state['product'])?->name : null)
                ->schema([
                    Select::make('product')->required()->searchable()->live()
                        ->options(fn () => Product::query()->where('active', true)->orderBy('name')->limit(300)->pluck('name', 'id')->all())
                        ->afterStateUpdated(fn (Set $set) => $set('prices', [])),
                    Toggle::make('highlighted')->label('Highlight this product')->inline(false),
                    Select::make('prices')->label('Prices')->multiple()->required()->maxItems(4)
                        ->helperText(__('One per billing interval; several intervals turn on the toggle (e.g. monthly / yearly).'))
                        ->options(fn (Get $get) => self::priceOptions($get('product'))),
                    TextInput::make('button_text')->maxLength(40)->placeholder(__('Subscribe')),
                    Textarea::make('features')->label('Features (one per line)')->rows(4)->columnSpanFull(),
                    Repeater::make('price_settings')->label('Per-price options')->columnSpanFull()->columns(3)->defaultItems(0)
                        ->addActionLabel(__('Add price options'))->maxItems(4)
                        ->schema([
                            Select::make('price')->required()->options(fn (Get $get) => array_intersect_key(
                                self::priceOptions($get('../../product')), array_flip((array) $get('../../prices'))
                            )),
                            TextInput::make('button_text')->maxLength(40)->placeholder(__('Same as the product')),
                            TextInput::make('trial_period_days')->label('Trial days')->numeric()->integer()->minValue(1)->maxValue(730),
                        ]),
                ]),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data  form state
     * @return array<string, mixed> PricingTableService input
     */
    public static function payload(array $data): array
    {
        return [
            'name' => $data['name'],
            'active' => (bool) ($data['active'] ?? true),
            'allow_promotion_codes' => (bool) ($data['allow_promotion_codes'] ?? false),
            'allowed_origins' => array_values($data['allowed_origins'] ?? []),
            'appearance' => ['primary_color' => $data['primary_color'] ?? null, 'background_color' => $data['background_color'] ?? null],
            'columns' => array_values(array_map(function (array $column) {
                $options = collect($column['price_settings'] ?? [])->keyBy('price');

                return [
                    'product' => $column['product'] ?? null,
                    'highlighted' => (bool) ($column['highlighted'] ?? false),
                    'button_text' => $column['button_text'] ?? null,
                    'features' => preg_split('/\R/', (string) ($column['features'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [],
                    'prices' => array_map(fn (string $price) => [
                        'price' => $price,
                        'button_text' => filled($options[$price]['button_text'] ?? null) ? $options[$price]['button_text'] : null,
                        'trial_period_days' => filled($options[$price]['trial_period_days'] ?? null) ? (int) $options[$price]['trial_period_days'] : null,
                    ], array_values($column['prices'] ?? [])),
                ];
            }, $data['columns'] ?? [])),
        ];
    }

    /** @return array<string, mixed> form state of a stored table */
    public static function fill(PricingTable $table): array
    {
        return [
            'name' => $table->name,
            'active' => $table->active,
            'allow_promotion_codes' => $table->allow_promotion_codes,
            'allowed_origins' => $table->allowed_origins ?? [],
            'primary_color' => $table->appearance['primary_color'] ?? null,
            'background_color' => $table->appearance['background_color'] ?? null,
            'columns' => array_map(fn (array $column) => [
                'product' => $column['product_id'],
                'highlighted' => $column['highlighted'],
                'button_text' => $column['button_text'],
                'features' => implode("\n", $column['features'] ?? []),
                'prices' => array_column($column['prices'], 'price_id'),
                'price_settings' => array_values(array_map(fn (array $p) => [
                    'price' => $p['price_id'], 'button_text' => $p['button_text'] ?? null, 'trial_period_days' => $p['trial_period_days'] ?? null,
                ], array_filter($column['prices'], fn (array $p) => ($p['button_text'] ?? null) || ($p['trial_period_days'] ?? null)))),
            ], $table->columns),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('active')->label('Status')->badge()->formatStateUsing(fn ($state) => __($state))->state(fn (PricingTable $t) => $t->active ? 'Active' : 'Inactive')
                    ->color(fn (string $state) => $state === 'Active' ? 'success' : 'gray'),
                TextColumn::make('columns')->label('Products')->state(fn (PricingTable $t) => count($t->columns)),
                TextColumn::make('id')->label('ID')->copyable(),
                TextColumn::make('created_at')->dateTime()->sortable(),
            ])
            ->recordUrl(fn (PricingTable $t) => static::getUrl('view', ['record' => $t]));
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Pricing table'))->columns(3)->schema([
                TextEntry::make('name'),
                TextEntry::make('status')->badge()->formatStateUsing(fn ($state) => __($state))->state(fn (PricingTable $t) => $t->active ? 'Active' : 'Inactive')
                    ->color(fn (string $state) => $state === 'Active' ? 'success' : 'gray'),
                TextEntry::make('id')->label('ID')->copyable(),
                TextEntry::make('allowed_origins')->label('Allowed websites')->placeholder(__('Only this dashboard'))->listWithLineBreaks()->columnSpan(2),
                TextEntry::make('public_url')->label('Page URL')->state(fn (PricingTable $t) => $t->url())->copyable(),
            ]),
            Section::make(__('Embed'))->description(__('Paste this where the table should appear, on a website listed under allowed websites.'))->schema([
                TextEntry::make('embed')->hiddenLabel()->state(fn (PricingTable $t) => $t->embedCode())->copyable()->copyMessage(__('Embed code copied'))->fontFamily('mono')->columnSpanFull(),
            ]),
            Section::make(__('Preview'))->schema([
                ViewEntry::make('preview')->hiddenLabel()->view('filament.pricing-tables.preview')
                    ->viewData(fn (PricingTable $t) => ['url' => $t->url()]),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPricingTables::route('/'),
            'create' => CreatePricingTable::route('/create'),
            'view' => ViewPricingTable::route('/{record}'),
            'edit' => EditPricingTable::route('/{record}/edit'),
        ];
    }

    /** @return array<string, string> */
    private static function priceOptions(?string $productId): array
    {
        if (! $productId) {
            return [];
        }

        return Price::query()->where('product_id', $productId)->where('active', true)->where('type', 'recurring')->latest('id')->get()
            ->mapWithKeys(fn (Price $p) => [$p->id => PriceForm::describe($p)])->all();
    }
}
