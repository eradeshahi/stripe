<?php

namespace App\Security;

use DateTimeInterface;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\URL;

/** Links that go out by email are built on APP_URL, never on the request's Host header. */
final class SecureUrl
{
    /** @param  array<string, mixed>  $parameters */
    public static function temporarySignedRoute(string $name, DateTimeInterface $expiration, array $parameters = []): string
    {
        return self::onAppUrl(fn () => URL::temporarySignedRoute($name, $expiration, $parameters));
    }

    /** @param  array<string, mixed>  $parameters */
    public static function route(string $name, array $parameters = []): string
    {
        return self::onAppUrl(fn () => URL::route($name, $parameters));
    }

    /** Runs $build with every generated URL rooted at APP_URL (for links built by vendor code). */
    public static function onAppUrl(callable $build): mixed
    {
        /** @var UrlGenerator $url */
        $url = app('url');
        $root = rtrim((string) config('app.url'), '/');

        $url->forceRootUrl($root);
        $url->forceScheme(parse_url($root, PHP_URL_SCHEME) ?: 'https');

        try {
            return $build();
        } finally {
            $url->forceRootUrl(null);
            $url->forceScheme(null);
        }
    }
}
