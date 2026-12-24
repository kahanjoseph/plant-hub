<?php

namespace App\Deer;

use App\Models\DeerTrainingFrameLabel;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Reads the photos detect.py keeps for model training: <root>/<camera>/<YYYY-MM-DD>/<file>.jpg, each described by a
 * line of that day's frames.jsonl. The detector owns these files; this class only reads them.
 *
 * @phpstan-type Guess array{label: string, score: float}
 * @phpstan-type Frame array{file: string, camera: string, observed_at: CarbonImmutable, kind: string, guesses: list<Guess>, deer_score: float, species: string, path: string}
 */
class TrainingFrames
{
    public const KINDS = ['deer', 'person', 'animal', 'empty'];

    private const FILE_PATTERN = '/^(?<camera>[A-Za-z0-9][A-Za-z0-9_-]*?)_(?<date>\d{8})T\d{6}_\d{3}_(?<kind>deer|person|animal|empty)\.jpg$/';

    private const CAMERA_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_-]*$/';

    /**
     * Frames observed within the range, newest first. Photos already pruned or still being written are left out.
     *
     * @return list<Frame>
     */
    public function between(CarbonImmutable $from, CarbonImmutable $to, ?string $camera = null): array
    {
        $from = $from->utc();
        $to = $to->utc();
        $frames = [];
        foreach ($this->cameras($camera) as $cameraKey) {
            foreach ($this->days($cameraKey) as $day) {
                if ($day < $from->toDateString() || $day > $to->toDateString()) {
                    continue;
                }

                foreach ($this->readDay($cameraKey, $day) as $frame) {
                    if ($frame['observed_at']->betweenIncluded($from, $to)) {
                        $frames[] = $frame;
                    }
                }
            }
        }

        usort($frames, fn (array $a, array $b): int => $b['observed_at'] <=> $a['observed_at']);

        return $frames;
    }

    /** @return Frame|null */
    public function find(string $file): ?array
    {
        if (preg_match(self::FILE_PATTERN, $file, $match) !== 1) {
            return null;
        }

        $day = CarbonImmutable::createFromFormat('!Ymd', $match['date'], 'UTC');
        if ($day === null) {
            return null;
        }

        foreach ($this->readDay($match['camera'], $day->toDateString()) as $frame) {
            if ($frame['file'] === $file) {
                return $frame;
            }
        }

        return null;
    }

    /**
     * @param  list<Frame>  $frames
     * @return array<string, DeerTrainingFrameLabel>
     */
    public function labelsFor(array $frames): array
    {
        if ($frames === []) {
            return [];
        }

        return DeerTrainingFrameLabel::query()
            ->whereIn('file', array_column($frames, 'file'))
            ->get()
            ->keyBy('file')
            ->all();
    }

    /**
     * The frame as tools show it: everything but its path on disk.
     *
     * @param  Frame  $frame
     * @return array<string, mixed>
     */
    public function present(array $frame, ?DeerTrainingFrameLabel $label): array
    {
        return [
            'file' => $frame['file'],
            'camera' => $frame['camera'],
            'observed_at' => $frame['observed_at']->toIso8601String(),
            'detector_kind' => $frame['kind'],
            'deer_score' => $frame['deer_score'],
            'top_guess' => $frame['guesses'][0] ?? null,
            'label' => $label?->only('label', 'deer_count', 'notes'),
        ];
    }

    /** @return array{files: int, bytes: int} */
    public function diskUsage(): array
    {
        $files = 0;
        $bytes = 0;
        foreach ($this->cameras() as $camera) {
            foreach ($this->days($camera) as $day) {
                foreach (File::files($this->root().DIRECTORY_SEPARATOR.$camera.DIRECTORY_SEPARATOR.$day) as $entry) {
                    $files += $entry->getExtension() === 'jpg' ? 1 : 0;
                    $bytes += $entry->getSize();
                }
            }
        }

        return ['files' => $files, 'bytes' => $bytes];
    }

    private function root(): string
    {
        return config()->string('deer.training_frames_path');
    }

    /** @return list<string> */
    private function cameras(?string $only = null): array
    {
        if ($only !== null) {
            return preg_match(self::CAMERA_PATTERN, $only) === 1 && is_dir($this->root().DIRECTORY_SEPARATOR.$only) ? [$only] : [];
        }

        return $this->directories($this->root(), self::CAMERA_PATTERN);
    }

    /** @return list<string> */
    private function days(string $camera): array
    {
        return $this->directories($this->root().DIRECTORY_SEPARATOR.$camera, '/^\d{4}-\d{2}-\d{2}$/');
    }

    /** @return list<string> */
    private function directories(string $path, string $pattern): array
    {
        if (! is_dir($path)) {
            return [];
        }

        $names = array_values(array_filter(
            array_map(basename(...), File::directories($path)),
            fn (string $name): bool => preg_match($pattern, $name) === 1,
        ));
        sort($names);

        return $names;
    }

    /** @return list<Frame> */
    private function readDay(string $camera, string $day): array
    {
        $folder = $this->root().DIRECTORY_SEPARATOR.$camera.DIRECTORY_SEPARATOR.$day;
        $logPath = $folder.DIRECTORY_SEPARATOR.'frames.jsonl';
        $log = is_file($logPath) ? file($logPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : false;
        if ($log === false) {
            return [];
        }

        $frames = [];
        foreach ($log as $line) {
            $record = json_decode($line, true);
            $frame = is_array($record) ? $this->frame($record, $camera, $folder) : null;
            if ($frame !== null) {
                $frames[] = $frame;
            }
        }

        return $frames;
    }

    /**
     * @param  array<mixed>  $record
     * @return Frame|null
     */
    private function frame(array $record, string $camera, string $folder): ?array
    {
        $file = $record['file'] ?? null;
        $kind = $record['kind'] ?? null;
        if (! is_string($file) || preg_match(self::FILE_PATTERN, $file, $match) !== 1 || $match['camera'] !== $camera
            || ! in_array($kind, self::KINDS, true) || ! is_string($record['observed_at'] ?? null)) {
            return null;
        }

        $path = $folder.DIRECTORY_SEPARATOR.$file;
        if (! is_file($path)) {
            return null;
        }

        try {
            $observedAt = CarbonImmutable::parse($record['observed_at'])->utc();
        } catch (Throwable) {
            return null;
        }

        $guesses = [];
        foreach (is_array($record['guesses'] ?? null) ? $record['guesses'] : [] as $guess) {
            if (is_array($guess) && is_string($guess['label'] ?? null) && is_numeric($guess['score'] ?? null)) {
                $guesses[] = ['label' => $guess['label'], 'score' => (float) $guess['score']];
            }
        }

        return [
            'file' => $file,
            'camera' => $camera,
            'observed_at' => $observedAt,
            'kind' => $kind,
            'guesses' => $guesses,
            'deer_score' => $this->deerScore($guesses),
            'species' => $this->species($kind, $guesses),
            'path' => $path,
        ];
    }

    /**
     * What SpeciesNet thinks the photo shows. "Possible deer" was kept for a small deer score behind a stronger guess.
     *
     * @param  list<Guess>  $guesses
     */
    private function species(string $kind, array $guesses): string
    {
        if ($kind === 'empty') {
            return 'Empty';
        }

        $names = explode(';', $guesses[0]['label'] ?? '');
        if ($kind === 'deer' && mb_strtolower($names[4] ?? '') !== 'odocoileus') {
            return 'Possible deer';
        }

        return ucfirst(end($names) ?: 'Unknown');
    }

    /**
     * The best SpeciesNet score for any deer (genus Odocoileus), matching how training_frames.py decides "deer".
     *
     * @param  list<Guess>  $guesses
     */
    private function deerScore(array $guesses): float
    {
        $best = 0.0;
        foreach ($guesses as $guess) {
            $names = explode(';', mb_strtolower($guess['label']));
            if (($names[4] ?? null) === 'odocoileus') {
                $best = max($best, $guess['score']);
            }
        }

        return $best;
    }
}
