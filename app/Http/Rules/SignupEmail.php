<?php

namespace App\Http\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;

/** Rejects disposable domains and, when enabled, domains that cannot receive mail. */
class SignupEmail implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $domain = Str::lower(Str::afterLast((string) $value, '@'));

        $blocked = array_map('strtolower', config('billing.signup.blocked_email_domains'));

        // Subdomains too: anything@inbox.mailinator.com is the same provider.
        if (collect($blocked)->contains(fn (string $b) => $domain === $b || str_ends_with($domain, '.'.$b))) {
            $fail('Disposable email addresses cannot be used to sign up.');

            return;
        }

        if (config('billing.signup.check_email_mx') && ! $this->acceptsMail($domain)) {
            $fail('This email domain does not appear to accept mail.');
        }
    }

    protected function acceptsMail(string $domain): bool
    {
        return $domain !== '' && (checkdnsrr($domain.'.', 'MX') || checkdnsrr($domain.'.', 'A'));
    }
}
