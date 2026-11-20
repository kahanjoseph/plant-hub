<?php

namespace App\Deer;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use SimpleXMLElement;
use Throwable;

class CameraControls
{
    public const STREAM_KEY = 'camera-01';

    public const CONTROL_LOCK = 'deer:'.self::STREAM_KEY.':control';

    private const LIGHT_PATH = '/ISAPI/Image/channels/1/SupplementLight';

    private const LIGHT_BACKUP = 'deer:'.self::STREAM_KEY.':supplementLightMode-backup';

    private const DETERRENT_LIGHT_BACKUP = 'deer:'.self::STREAM_KEY.':deterrent-light-backup';

    private const SPEAKER_PATH = '/ISAPI/System/TwoWayAudio/channels/1';

    private const SPEAKER_BACKUP = 'deer:'.self::STREAM_KEY.':speakerVolume-backup';

    private const DETERRENT_SPEAKER_BACKUP = 'deer:'.self::STREAM_KEY.':deterrent-speaker-backup';

    private const AUDIO_PATH = '/ISAPI/Event/triggers/notifications/AudioAlarm';

    private const BARK_NAME = 'Plants test dog bark';

    public static function configured(): bool
    {
        return config()->string('deer.camera_control.url') !== '';
    }

    public static function lightOn(): bool
    {
        return Cache::has(self::LIGHT_BACKUP);
    }

    public function setLight(bool $enabled): void
    {
        $this->setLightOverride($enabled, self::LIGHT_BACKUP);
    }

    public function runDeterrent(): void
    {
        $pulseLight = ! self::lightOn();
        if ($pulseLight) {
            $this->setLightOverride(true, self::DETERRENT_LIGHT_BACKUP);
        }
        $lightOffAt = now()->addSeconds(5);

        try {
            $this->playSoundWithVolume('bark', 100, self::DETERRENT_SPEAKER_BACKUP, repeats: 2);
        } finally {
            if ($pulseLight) {
                if (now()->lt($lightOffAt)) {
                    Sleep::until($lightOffAt);
                }

                $this->setLightOverride(false, self::DETERRENT_LIGHT_BACKUP);
            }
        }
    }

    public function restoreDeterrentSettings(): void
    {
        try {
            $this->setLightOverride(false, self::DETERRENT_LIGHT_BACKUP);
        } finally {
            $speaker = Cache::get(self::DETERRENT_SPEAKER_BACKUP);
            if (is_string($speaker)) {
                $this->restoreSetting(self::SPEAKER_PATH, self::DETERRENT_SPEAKER_BACKUP, $speaker, 'speaker volume');
            }
        }
    }

    private function setLightOverride(bool $enabled, string $key): void
    {
        $original = Cache::get($key);

        if (! $enabled) {
            if (is_string($original)) {
                $this->restoreSetting(self::LIGHT_PATH, $key, $original, 'light setting');
            }

            return;
        }

        if (is_string($original)) {
            return;
        }

        [$original, $settings] = $this->readSetting(self::LIGHT_PATH, 'supplementLightMode', 'light setting');
        $settings->supplementLightMode = 'colorVuWhiteLight';
        abort_unless(Cache::forever($key, $original), 503, 'Could not save the previous light setting.');

        try {
            $this->writeSetting(self::LIGHT_PATH, $settings, 'light setting');
        } catch (Throwable $exception) {
            $this->restoreSetting(self::LIGHT_PATH, $key, $original, 'light setting');

            throw $exception;
        }
    }

    public function playSound(string $sound, int $volume): string
    {
        return $this->playSoundWithVolume($sound, $volume, self::SPEAKER_BACKUP, repeats: 1);
    }

    private function playSoundWithVolume(string $sound, int $volume, string $key, int $repeats): string
    {
        return $this->withTemporarySetting(
            self::SPEAKER_PATH,
            $key,
            'speakerVolume',
            (string) $volume,
            'speaker volume',
            function () use ($sound, $repeats): string {
                $id = $sound === 'bark' ? $this->barkId() : 12;
                for ($play = 0; $play < $repeats; $play++) {
                    $response = $this->client()->acceptJson()->withBody('{}', 'application/json')
                        ->put(self::AUDIO_PATH.'/'.$id.'/test?format=json');
                    abort_unless(
                        $response->successful() && (int) $response->json('statusCode') === 1,
                        502,
                        'The camera rejected the sound command.',
                    );

                    Sleep::for($repeats === 1 ? 2000 : 1500)->milliseconds();
                }

                return 'The camera accepted the sound command.';
            },
        );
    }

    private function barkId(): int
    {
        $info = $this->client()->acceptJson()->get(self::AUDIO_PATH.'/customAudioInfo?format=json');
        abort_unless($info->successful(), 502, 'Could not check the camera’s stored sounds.');

        $sounds = $info->json('CustomAudioInfo.CustomAudioList');
        $bark = collect(is_array($sounds) ? $sounds : [])->firstWhere('customAudioName', self::BARK_NAME);
        abort_unless((int) data_get($bark, 'customAudioID') === 1, 503, 'The dog bark clip is missing from the camera.');

        return 13;
    }

    /** @param Closure(): string $test */
    private function withTemporarySetting(
        string $path,
        string $key,
        string $element,
        string $value,
        string $label,
        Closure $test,
    ): string {
        $backup = Cache::get($key);
        if (is_string($backup)) {
            $this->restoreSetting($path, $key, $backup, $label);

            return "Previous {$label} restored. Run the test again.";
        }

        [$original, $settings] = $this->readSetting($path, $element, $label);

        if ((string) $settings->{$element} === $value) {
            return $test();
        }

        $settings->{$element} = $value;
        abort_unless(Cache::forever($key, $original), 503, "Could not save the previous {$label}.");

        try {
            $this->writeSetting($path, $settings, $label);

            return $test();
        } finally {
            $this->restoreSetting($path, $key, $original, $label);
        }
    }

    /** @return array{string, SimpleXMLElement} */
    private function readSetting(string $path, string $element, string $label): array
    {
        $current = $this->client()->get($path);
        $original = $current->body();
        $settings = @simplexml_load_string($original, options: LIBXML_NONET);
        abort_unless($current->successful() && $settings !== false && isset($settings->{$element}), 502, "Could not read the current {$label}.");

        return [$original, $settings];
    }

    private function writeSetting(string $path, SimpleXMLElement $settings, string $label): void
    {
        $updated = $settings->asXML();
        abort_unless(is_string($updated), 502, "Could not prepare the test {$label}.");
        $response = $this->client()->withBody($updated, 'application/xml')->put($path);
        abort_unless($response->successful() && $this->xmlStatus($response->body()) === '1', 502, "The camera rejected the test {$label}.");
    }

    private function restoreSetting(string $path, string $key, string $original, string $label): void
    {
        $message = "The camera did not confirm restoration of the previous {$label}. Run this test again to retry.";

        try {
            $response = $this->client()->withBody($original, 'application/xml')->retry(2, 200, throw: false)
                ->put($path);
        } catch (ConnectionException) {
            abort(503, $message);
        }

        abort_unless($response->successful() && $this->xmlStatus($response->body()) === '1', 502, $message);
        Cache::forget($key);
    }

    private function client(): PendingRequest
    {
        $url = parse_url(config()->string('deer.camera_control.url'));
        abort_unless(
            isset($url['scheme'], $url['host'], $url['user'], $url['pass']) && $url['scheme'] === 'http',
            503,
            'Camera controls are unavailable.',
        );

        $origin = 'http://'.$url['host'].(isset($url['port']) ? ':'.$url['port'] : '');

        return Http::baseUrl($origin)->withDigestAuth(rawurldecode($url['user']), rawurldecode($url['pass']))
            ->connectTimeout(2)->timeout(3)->withoutRedirecting();
    }

    private function xmlStatus(string $body): string
    {
        $xml = @simplexml_load_string($body, options: LIBXML_NONET);

        return $xml instanceof SimpleXMLElement ? (string) $xml->statusCode : '';
    }
}
