<?php

namespace App\Filament\Resources\Products;

use App\Billing\Support\Locale;
use App\Filament\Concerns\AuthorizesByRole;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\Pages\ViewProduct;
use App\Filament\Resources\Products\RelationManagers\FeaturesRelationManager;
use App\Filament\Resources\Products\RelationManagers\PricesRelationManager;
use App\Filament\Support\NavGroups;
use App\Models\Product;
use BackedEnum;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use UnitEnum;

class ProductResource extends Resource
{
    use AuthorizesByRole, TranslatesResourceLabels;

    protected static ?string $model = Product::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::CATALOG;

    protected static ?int $navigationSort = 10;

    protected static ?string $navigationLabel = 'Products';

    protected static ?string $recordTitleAttribute = 'name';

    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'id'];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components(ProductForm::schema(creating: true));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn ($query) => $query->with('defaultPrice')->withCount('prices'))
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('active')->badge()->formatStateUsing(fn ($state) => Locale::value($state))->state(fn (Product $p) => $p->active ? 'Active' : 'Archived')
                    ->color(fn (string $state) => $state === 'Active' ? 'success' : 'gray'),
                TextColumn::make('default_price')->label('Default price')
                    ->state(fn (Product $p) => $p->defaultPrice ? PriceForm::describe($p->defaultPrice) : null)->placeholder('-'),
                TextColumn::make('prices_count')->label('Prices')->sortable(),
                TextColumn::make('id')->label('ID')->searchable()->copyable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->localDateTime()->sortable(),
            ])
            ->filters([
                TernaryFilter::make('active')->label('Status')->trueLabel(__('Active'))->falseLabel(__('Archived'))->default(true),
            ])
            ->recordUrl(fn (Product $p) => static::getUrl('view', ['record' => $p]));
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Product'))->columns(3)->schema([
                TextEntry::make('name'),
                TextEntry::make('status')->badge()->formatStateUsing(fn ($state) => Locale::value($state))->state(fn (Product $p) => $p->active ? 'Active' : 'Archived')
                    ->color(fn (string $state) => $state === 'Active' ? 'success' : 'gray'),
                TextEntry::make('id')->label('ID')->copyable(),
                TextEntry::make('description')->placeholder('-')->columnSpan(2),
                TextEntry::make('unit_label')->placeholder('-'),
                TextEntry::make('statement_descriptor')->placeholder('-'),
                TextEntry::make('url')->placeholder('-'),
                TextEntry::make('created_at')->localDateTime(),
            ]),
        ]);
    }

    public static function getRelations(): array
    {
        return [PricesRelationManager::class, FeaturesRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProducts::route('/'),
            'create' => CreateProduct::route('/create'),
            'view' => ViewProduct::route('/{record}'),
        ];
    }
}
