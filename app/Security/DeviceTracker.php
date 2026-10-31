<?php

namespace App\Security;

use App\Models\User;
use App\Models\UserDevice;
use App\Notifications\Security\SecurityAlert;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Known devices: user agent + IP network (/24 for IPv4, /48 for IPv6). A sign-in from an unknown one is emailed. */
final class DeviceTracker
{
    public static function fingerprint(?string $userAgent, ?string $ip): string
    {
        return hash('sha256', Str::lower(trim((string) $userAgent)).'|'.self::network($ip));
    }

    public static function network(?string $ip): string
    {
        if ($ip === null || ($packed = @inet_pton($ip)) === false) {
            return '';
        }

        $keep = strlen($packed) === 4 ? 3 : 6;
        $masked = substr($packed, 0, $keep).str_repeat("\0", strlen($packed) - $keep);

        return (string) inet_ntop($masked).(strlen($packed) === 4 ? '/24' : '/48');
    }

    /** @return bool whether the device was new (and the user has signed in before, so an email went out) */
    public function signedIn(User $user, Request $request): bool
    {
        $fingerprint = self::fingerprint($request->userAgent(), $request->ip());
        $device = $user->devices()->where('fingerprint', $fingerprint)->first();

        if ($device) {
            $device->forceFill(['last_seen_at' => now(), 'ip' => $request->ip()])->save();

            return false;
        }

        $hadDevices = $user->devices()->exists();

        UserDevice::create([
            'user_id' => $user->getKey(),
            'fingerprint' => $fingerprint,
            'user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
            'ip' => $request->ip(),
            'last_seen_at' => now(),
        ]);

        if (! $hadDevices) {
            return false;
        }

        app(SecurityLog::class)->record('new_device', $user, ['network' => self::network($request->ip())]);
        $user->notify(new SecurityAlert(SecurityAlert::NEW_DEVICE, $request->ip(), $request->userAgent()));

        return true;
    }
}
