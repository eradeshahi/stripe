<?php

namespace App\Notifications\Concerns;

use App\Billing\Support\Locale;
use App\Models\User;
use Closure;
use Illuminate\Notifications\Messages\MailMessage;

trait RendersInRecipientLocale
{
    /** Builds the mail in the recipient's dashboard language (user override, else account language); English for anyone else. */
    protected function localized(object $notifiable, Closure $build): MailMessage
    {
        $locale = $notifiable instanceof User ? Locale::forUser($notifiable, $notifiable->account) : Locale::DEFAULT;

        return Locale::run($locale, $build);
    }
}
