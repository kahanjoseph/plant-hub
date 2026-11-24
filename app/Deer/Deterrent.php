<?php

namespace App\Deer;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class Deterrent
{
    private const ARMING_KEY = 'deer:'.CameraControls::STREAM_KEY.':deterrent-arming-session';

    /** @phpstan-impure */
    public static function armedSession(): ?string
    {
        return Cache::get(self::ARMING_KEY);
    }

    public static function setArmed(bool $armed): void
    {
        if ($armed) {
            $session = self::armedSession() ?? (string) Str::uuid();
            abort_unless(Cache::forever(self::ARMING_KEY, $session), 503, 'Could not arm the deer deterrent.');
        } else {
            Cache::forget(self::ARMING_KEY);
            abort_if(self::armedSession() !== null, 503, 'Could not disarm the deer deterrent.');
        }
    }

    /** @phpstan-impure */
    public static function isFresh(CarbonImmutable $observedAt): bool
    {
        return $observedAt->between(now()->subSeconds(8), now()->addSeconds(2));
    }
}
