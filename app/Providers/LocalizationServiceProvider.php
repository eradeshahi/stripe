<?php

namespace App\Providers;

use App\Billing\Support\JalaliDate;
use App\Billing\Support\Locale;
use App\Livewire\LanguagePreference;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Auth\Pages\EditProfile;
use Filament\Forms\Components\Field;
use Filament\Infolists\Components\Entry;
use Filament\Infolists\Components\TextEntry;
use Filament\Support\Facades\FilamentView;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\BaseFilter;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

/** Persian localization of the dashboard: label translation, Jalali dates, the Persian font and the profile language form. */
class LocalizationServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Labels written in English (explicit or derived from the field name) are looked up in lang/<locale>.json.
        foreach ([Field::class, Column::class, Entry::class, BaseFilter::class, Action::class] as $component) {
            $component::configureUsing(fn ($instance) => $instance->translateLabel());
        }

        foreach ([TextColumn::class, TextEntry::class] as $component) {
            $component::macro('localDate', fn () => $this->localDates(false));
            $component::macro('localDateTime', fn () => $this->localDates(true));
            $component::macro('localDates', function (bool $time) {
                $this->{$time ? 'dateTime' : 'date'}();

                if (! Locale::isPersian()) {
                    return $this;
                }

                return $this->formatStateUsing(fn ($state) => blank($state)
                    ? null
                    : JalaliDate::format(Carbon::parse($state), $time ? JalaliDate::DATE_TIME : JalaliDate::DATE, $this->getTimezone($state)));
            });
        }

        Livewire::component('language-preference', LanguagePreference::class);

        FilamentView::registerRenderHook(PanelsRenderHook::HEAD_END, fn () => Blade::render('@include("localization.styles")'));

        // Matched on the page class, not the route, so the form survives the profile page's Livewire re-render on save.
        foreach ([PanelsRenderHook::PAGE_END, PanelsRenderHook::SIMPLE_PAGE_END] as $hook) {
            FilamentView::registerRenderHook($hook, fn (array $scopes = []) => collect($scopes)->contains(fn ($scope) => is_a($scope, EditProfile::class, true))
                ? Blade::render('<livewire:language-preference />')
                : '');
        }
    }
}
