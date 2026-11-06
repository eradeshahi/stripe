<?php

namespace App\Livewire;

use App\Billing\Support\Locale;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Component;

/** The signed-in user's own dashboard language, shown under the profile form. Empty follows the account setting. */
class LanguagePreference extends Component
{
    public string $locale = '';

    public function mount(): void
    {
        $this->locale = (string) Auth::user()?->locale;
    }

    public function save(): void
    {
        $user = Auth::user();

        abort_unless($user, 403);

        $this->validate(['locale' => ['nullable', Rule::in(Locale::SUPPORTED)]]);

        $user->forceFill(['locale' => $this->locale ?: null])->save();

        Notification::make()->success()->title(__('Language saved'))->send();

        $this->redirect(Filament::getProfileUrl(), navigate: false);
    }

    public function render(): View
    {
        return view('livewire.language-preference', [
            'options' => ['' => __('Use the account language'), 'en' => 'English', 'fa' => 'فارسی'],
        ]);
    }
}
