<?php

namespace App\Deer;

use App\Models\DeerCamera;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class Archive
{
    /** @return list<array{start: string, end: string}>|null */
    public function ranges(DeerCamera $camera, CarbonImmutable $from, ?CarbonImmutable $to = null): ?array
    {
        try {
            $response = Http::connectTimeout(1)->timeout(3)->get($this->baseUrl().'/list', array_filter([
                'path' => $camera->stream_key,
                'start' => $from->toIso8601String(),
                'end' => $to?->toIso8601String(),
            ]));
        } catch (ConnectionException) {
            return null;
        }

        if ($response->notFound()) {
            return [];
        }

        $recordings = $response->json();
        if (! $response->successful() || ! is_array($recordings)) {
            return null;
        }

        $ranges = [];
        foreach ($recordings as $recording) {
            if (! is_array($recording) || ! is_string($recording['start'] ?? null) || ! is_numeric($recording['duration'] ?? null)) {
                continue;
            }

            $start = CarbonImmutable::parse($recording['start'])->utc();
            $end = $start->addMicroseconds((int) round((float) $recording['duration'] * 1000000));
            $ranges[] = [
                'start' => $start->max($from)->format('Y-m-d\TH:i:s.uP'),
                'end' => $end->format('Y-m-d\TH:i:s.uP'),
            ];
        }

        return $ranges;
    }

    public function url(DeerCamera $camera, CarbonImmutable $start, int|float $duration, string $format = 'fmp4'): string
    {
        return $this->baseUrl().'/get?'.http_build_query([
            'path' => $camera->stream_key,
            'start' => $start->format('Y-m-d\TH:i:s.uP'),
            'duration' => $duration,
            'format' => $format,
        ]);
    }

    private function baseUrl(): string
    {
        return rtrim(config()->string('deer.playback_url'), '/');
    }
}
