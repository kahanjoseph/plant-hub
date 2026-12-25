<?php

namespace App\Jobs;

use App\Models\DeerModelRun;
use App\Models\DeerSighting;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Shares the clip worker, so only one model runs at a time and a new clip waits until it is done.
 */
class RunDeerModel implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public int $runId)
    {
        $this->onConnection('database')->onQueue('deer-clips');
    }

    public function handle(): void
    {
        $run = DeerModelRun::query()->with('sighting')->findOrFail($this->runId);
        $sighting = $run->sighting;
        /** @var array{weights: ?string, checks_per_second: float, confidence: array{deer: float, person: float}} $model */
        $model = config()->array("deer.models.{$run->model}");
        $run->update(['status' => 'running']);

        $command = [
            config()->string('deer.python'), app_path('Deer/run_model.py'), $sighting->clipPath(),
            '--checks-per-second', (string) $model['checks_per_second'],
            '--deer', (string) $model['confidence']['deer'],
            '--person', (string) $model['confidence']['person'],
            '--ffmpeg', config()->string('deer.ffmpeg'),
        ];
        if ($model['weights'] !== null) {
            array_push($command, '--weights', $model['weights']);
        }

        $output = Process::timeout($this->timeout - 60)->run($command)->throw()->output();
        /** @var array{fps: float, deer: array{second: ?float, confidence: float}, person: array{second: ?float, confidence: float}} $result */
        $result = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

        $run->update([
            'status' => 'ready',
            'fps' => $result['fps'],
            'first_deer_at' => $this->time($sighting, $result['deer']['second']),
            'deer_confidence' => $result['deer']['confidence'],
            'first_person_at' => $this->time($sighting, $result['person']['second']),
            'person_confidence' => $result['person']['confidence'],
        ]);
    }

    private function time(DeerSighting $sighting, ?float $second): ?CarbonImmutable
    {
        return $second === null ? null : $sighting->clipStartedAt()->addMilliseconds((int) round($second * 1000));
    }

    public function failed(?Throwable $failure): void
    {
        DeerModelRun::query()->whereKey($this->runId)->update(['status' => 'failed']);
    }
}
