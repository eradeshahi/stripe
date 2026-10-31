<?php

namespace App\Security;

use Closure;
use Illuminate\Validation\Rules\Password;

/**
 * NIST 800-63B: length (12-128) instead of composition rules, plus a local blocklist of common passwords, the
 * user's own email/name, and (when auth.password_breach_check is on) the HaveIBeenPwned k-anonymity check.
 * Registered as Password::defaults(), so Filament's profile and reset pages use it.
 */
final class PasswordPolicy
{
    public const MIN = 12;

    public const MAX = 128;

    public static function defaults(): Password
    {
        $rule = Password::min(self::MIN)->max(self::MAX)->rules([self::notCommon()]);

        return config('auth.password_breach_check') ? $rule->uncompromised() : $rule;
    }

    /** @return array<int, mixed> the default rule plus a check against the account's own email and name */
    public static function rules(?string $email = null, ?string $name = null): array
    {
        return [Password::default(), self::notPersonal($email, $name)];
    }

    public static function notCommon(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value)) {
                return;
            }

            $normalized = mb_strtolower($value);

            if (count(array_unique(mb_str_split($normalized))) <= 2 || in_array($normalized, self::common(), true)) {
                $fail('This password is too common. Choose a less predictable one, such as a passphrase.');
            }
        };
    }

    public static function notPersonal(?string $email, ?string $name): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($email, $name): void {
            if (! is_string($value)) {
                return;
            }

            $password = mb_strtolower($value);
            $parts = array_filter([
                mb_strtolower((string) $email),
                mb_strtolower(strstr((string) $email, '@', true) ?: ''),
                mb_strtolower(trim((string) $name)),
            ], fn (string $part) => mb_strlen($part) >= 4);

            foreach ($parts as $part) {
                if ($password === $part || str_contains($password, $part)) {
                    $fail('The password must not contain your email address or name.');

                    return;
                }
            }
        };
    }

    /** @return list<string> */
    private static function common(): array
    {
        static $list = null;

        return $list ??= array_values(array_filter(array_map(
            fn (string $line) => mb_strtolower(trim($line)),
            file(resource_path('security/common-passwords.txt')) ?: [],
        )));
    }
}
