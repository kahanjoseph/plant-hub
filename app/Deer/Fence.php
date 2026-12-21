<?php

namespace App\Deer;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * The electric fence in front of the deer camera, switched by a Tasmota plug.
 *
 * It may run only during its configured night hours and never within the
 * cooldown after the detector last saw a person.
 */
class Fence
{
    private const HUMAN_SEEN_KEY = 'deer:fence:human-seen-at';

    public static function configured(): bool
    {
        return config()->string('deer.fence.url') !== '';
    }

    public static function recordHuman(CarbonImmutable $observedAt): void
    {
        Cache::lock(self::HUMAN_SEEN_KEY.':lock', 5)->block(5, function () use ($observedAt): void {
            $last = self::humanSeenAt();
            if ($last === null || $observedAt->gt($last)) {
                Cache::forever(self::HUMAN_SEEN_KEY, $observedAt->getTimestamp());
            }
        });
    }

    /** @phpstan-impure */
    public static function humanSeenAt(): ?CarbonImmutable
    {
        $timestamp = Cache::get(self::HUMAN_SEEN_KEY);

        return is_int($timestamp) ? CarbonImmutable::createFromTimestamp($timestamp) : null;
    }

    /** @phpstan-impure */
    public static function inHumanCooldown(): bool
    {
        $seenAt = self::humanSeenAt();

        return $seenAt !== null
            && now()->lt($seenAt->addMinutes(config()->integer('deer.fence.human_cooldown_minutes')));
    }

    /** @phpstan-impure */
    public static function withinHours(): bool
    {
        $local = now()->setTimezone(config()->string('deer.fence.timezone'));
        $minute = $local->hour * 60 + $local->minute;
        $start = self::minuteOfDay(config()->string('deer.fence.starts_at'));
        $end = self::minuteOfDay(config()->string('deer.fence.ends_at'));
        if ($start === null || $end === null) {
            return false;
        }

        return $start <= $end
            ? $minute >= $start && $minute < $end
            : $minute >= $start || $minute < $end;
    }

    /** A badly written time keeps the fence off rather than failing the deer event. */
    private static function minuteOfDay(string $time): ?int
    {
        if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $time, $parts) !== 1) {
            report(new InvalidArgumentException("Fence time \"{$time}\" must be HH:MM."));

            return null;
        }

        return (int) $parts[1] * 60 + (int) $parts[2];
    }

    /** @phpstan-impure */
    public static function mayRun(): bool
    {
        return self::configured() && self::withinHours() && ! self::inHumanCooldown();
    }

    /**
     * Sets the plug's own shutoff timer first, so the fence turns itself off
     * even if this server never sends Power Off. Without that confirmation
     * the fence stays off.
     */
    public function turnOn(): void
    {
        $pulseTime = self::pulseTime(config()->integer('deer.fence.max_on_seconds'));
        $response = $this->command('PulseTime1 '.$pulseTime);
        if ($response->json('PulseTime1.Set') !== $pulseTime) {
            throw new RuntimeException('The fence plug did not confirm its shutoff timer; leaving the fence off.');
        }

        $this->setPower('On');
    }

    public function turnOff(): void
    {
        $this->setPower('Off');
    }

    /** Tasmota counts PulseTime 1 to 111 in tenths of a second and higher values as seconds plus 100. */
    public static function pulseTime(int $seconds): int
    {
        if ($seconds < 1 || $seconds > 64800) {
            throw new InvalidArgumentException('The fence run time must be between 1 and 64800 seconds.');
        }

        return $seconds <= 11 ? $seconds * 10 : $seconds + 100;
    }

    private function setPower(string $state): void
    {
        $response = $this->command('Power '.$state);

        if (strcasecmp((string) ($response->json('POWER') ?? $response->json('POWER1')), $state) !== 0) {
            throw new RuntimeException("The fence plug did not confirm Power {$state}.");
        }
    }

    /** The plug's Wi-Fi is weak, so a lost request is sent once more after a short pause. */
    private function command(string $command): Response
    {
        return Http::connectTimeout(2)->timeout(3)
            ->retry(2, 250, fn (Throwable $exception): bool => $exception instanceof ConnectionException)
            ->get(rtrim(config()->string('deer.fence.url'), '/').'/cm', ['cmnd' => $command])
            ->throw();
    }
}
