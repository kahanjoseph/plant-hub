<?php

namespace App\Http\Controllers;

use App\Deer\TrainingFrames;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * @phpstan-import-type Frame from TrainingFrames
 */
class DeerTrainingPhotoController extends Controller
{
    private const PER_PAGE = 48;

    public function index(Request $request, TrainingFrames $trainingFrames): Response
    {
        $filters = $request->validate([
            'species' => ['nullable', 'string', 'max:100'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'from' => ['nullable', 'date_format:H:i'],
            'to' => ['nullable', 'date_format:H:i'],
        ]);
        $species = $filters['species'] ?? null;
        $frames = $this->framesTakenAt($trainingFrames, $filters['date'] ?? null, $filters['from'] ?? '00:00', $filters['to'] ?? '23:59');

        $counts = array_count_values(array_column($frames, 'species'));
        if ($species !== null) {
            $counts += [$species => 0];
            $frames = array_values(array_filter($frames, fn (array $frame): bool => $frame['species'] === $species));
        }
        ksort($counts, SORT_NATURAL | SORT_FLAG_CASE);

        $page = LengthAwarePaginator::resolveCurrentPage();
        $photos = new LengthAwarePaginator(
            array_map(fn (array $frame): array => [
                'file' => $frame['file'],
                'observed_at' => $frame['observed_at']->toIso8601String(),
                'species' => $frame['species'],
                'deer_score' => $frame['deer_score'],
                'guesses' => $frame['guesses'],
            ], array_slice($frames, ($page - 1) * self::PER_PAGE, self::PER_PAGE)),
            count($frames),
            self::PER_PAGE,
            $page,
            ['path' => $request->url()],
        );

        return Inertia::render('deer/TrainingPhotos', [
            'photos' => $photos->appends(array_filter($filters)),
            'species' => array_map(
                fn (string $name, int $count): array => ['name' => $name, 'count' => $count],
                array_map(strval(...), array_keys($counts)),
                array_values($counts),
            ),
            'filters' => [
                'species' => $species,
                'date' => $filters['date'] ?? null,
                'from' => $filters['from'] ?? null,
                'to' => $filters['to'] ?? null,
            ],
            'timezone' => $this->timezone(),
        ]);
    }

    public function show(string $file, TrainingFrames $trainingFrames): BinaryFileResponse
    {
        $frame = $trainingFrames->find($file);
        abort_if($frame === null, 404);

        return response()->file($frame['path'], ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=86400']);
    }

    /**
     * Photos by yard time, newest first. A "from" later than "to" runs past midnight, and the early hours then belong
     * to the date the night began. Without a date, the times apply to every day.
     *
     * @return list<Frame>
     */
    private function framesTakenAt(TrainingFrames $trainingFrames, ?string $date, string $from, string $to): array
    {
        $day = $date === null ? null : CarbonImmutable::parse($date, $this->timezone());
        $frames = $trainingFrames->between(
            $day ?? CarbonImmutable::createFromTimestampUTC(0),
            $day?->addDays(2) ?? now()->toImmutable(),
        );
        $overnight = $from > $to;

        return array_values(array_filter($frames, function (array $frame) use ($date, $from, $to, $overnight): bool {
            $local = $frame['observed_at']->setTimezone($this->timezone());
            $time = $local->format('H:i');
            $matchesTime = $overnight ? $time >= $from || $time <= $to : $time >= $from && $time <= $to;
            $startedOn = $overnight && $time <= $to ? $local->subDay() : $local;

            return $matchesTime && ($date === null || $startedOn->toDateString() === $date);
        }));
    }

    private function timezone(): string
    {
        return config()->string('deer.fence.timezone');
    }
}
