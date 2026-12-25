<?php

use App\Deer\Archive;
use App\Jobs\RunDeerModel;
use App\Jobs\SaveDeerClip;
use App\Models\DeerCamera;
use App\Models\DeerModelRun;
use App\Models\DeerSighting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\Exceptions\ProcessFailedException;
use Illuminate\Process\FakeProcessResult;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('queues any listed model once until its run is over', function (): void {
    Queue::fake();
    $sighting = DeerSighting::factory()->create(['clip_status' => 'ready']);
    $this->actingAs(User::factory()->create());

    foreach (array_keys(config('deer.models')) as $model) {
        $this->post(route('deer.run-model', $sighting), ['model' => $model])->assertRedirect();
        $this->post(route('deer.run-model', $sighting), ['model' => $model])->assertRedirect();
    }
    Queue::assertPushedOn('deer-clips', RunDeerModel::class);
    Queue::assertPushed(RunDeerModel::class, count(config('deer.models')));

    $sighting->modelRuns()->update(['status' => 'ready']);
    $this->post(route('deer.run-model', $sighting), ['model' => 'yard-only-640'])->assertRedirect();
    expect($sighting->modelRuns()->where('model', 'yard-only-640')->sole()->status)->toBe('pending');
});

it('refuses unknown models, sightings without a clip and unverified accounts', function (): void {
    Queue::fake();
    $sighting = DeerSighting::factory()->create(['clip_status' => 'ready']);
    $withoutClip = DeerSighting::factory()->create(['clip_status' => 'deleted']);

    $this->post(route('deer.run-model', $sighting), ['model' => 'yard-only-640'])->assertRedirect(route('login'));
    $this->actingAs(User::factory()->unverified()->create())
        ->post(route('deer.run-model', $sighting), ['model' => 'yard-only-640'])->assertRedirect(route('verification.notice'));

    $this->actingAs(User::factory()->create());
    $this->post(route('deer.run-model', $sighting), ['model' => 'unknown'])->assertInvalid('model');
    $this->post(route('deer.run-model', $withoutClip), ['model' => 'yard-only-640'])->assertConflict();
    Queue::assertNothingPushed();
});

it('saves when the model first saw each kind and its speed, and lists them with the sighting', function (): void {
    $sighting = DeerSighting::factory()->create(['clip_status' => 'ready', 'clip_started_at' => '2026-12-06 06:38:26']);
    $run = DeerModelRun::factory()->for($sighting, 'sighting')->create();
    Process::fake(fn (): FakeProcessResult => Process::result(json_encode([
        'fps' => 11.8,
        'deer' => ['second' => 15.5, 'confidence' => 0.91],
        'person' => ['second' => null, 'confidence' => 0.12],
    ])));

    (new RunDeerModel($run->id))->handle();

    Process::assertRan(fn (PendingProcess $process): bool => in_array($sighting->clipPath(), $process->command, true)
        && in_array(config('deer.models.yard-only-640.weights'), $process->command, true));
    Http::fake(['http://127.0.0.1:19996/list*' => Http::response([])]);
    $this->actingAs(User::factory()->create())->withoutVite()->get(route('deer.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('models', count(config('deer.models')))
            ->where('sightings.data.0.model_runs.0.status', 'ready')
            ->where('sightings.data.0.model_runs.0.fps', 11.8)
            ->where('sightings.data.0.model_runs.0.first_deer_at', '2026-12-06T06:38:41.500000Z')
            ->where('sightings.data.0.model_runs.0.first_person_at', null));
});

it('marks a run that breaks as failed', function (): void {
    $run = DeerModelRun::factory()->create();
    Process::fake(fn (): FakeProcessResult => Process::result(exitCode: 1));
    $job = new RunDeerModel($run->id);

    expect(fn () => $job->handle())->toThrow(ProcessFailedException::class);
    $job->failed(null);

    expect($run->refresh()->status)->toBe('failed');
});

it('has the weights file of every listed model', function (): void {
    expect(array_filter(array_column(config('deer.models'), 'weights')))->each->toBeFile();
});

it('saves 30 seconds of video before and after a sighting', function (): void {
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'deer-'.Str::uuid();
    config(['deer.clips_path' => $directory, 'deer.reserve_bytes' => 0]);
    $sighting = DeerSighting::factory()->for(DeerCamera::factory(), 'camera')->create([
        'started_at' => '2026-12-06 06:38:56', 'ended_at' => '2026-12-06 06:39:56',
    ]);
    Http::fake(['http://127.0.0.1:19996/list?*' => Http::response([['start' => '2026-12-06T06:00:00Z', 'duration' => 7200]])]);
    Process::fake(function (PendingProcess $process): FakeProcessResult {
        File::put($process->command[array_key_last($process->command)], 'MP4');

        return Process::result();
    });

    try {
        (new SaveDeerClip($sighting->id))->handle(app(Archive::class));

        Process::assertRan(fn (PendingProcess $process): bool => str_contains(implode(' ', $process->command), 'duration=120'));
        expect($sighting->refresh()->clipStartedAt()->toIso8601String())->toBe('2026-12-06T06:38:26+00:00');
    } finally {
        File::deleteDirectory($directory);
    }
});
