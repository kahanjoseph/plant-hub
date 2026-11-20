<?php

use App\Deer\CameraControls;
use App\Deer\Deterrent;
use App\Jobs\RestoreDeerDeterrent;
use App\Jobs\RunDeerDeterrent;
use App\Jobs\SaveDeerClip;
use App\Models\DeerCamera;
use App\Models\DeerSighting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'deer.camera_control.url' => 'http://camera-user:camera-password@192.0.2.1',
        'deer.ingest_token' => 'test-token',
        'deer.telegram.enabled' => false,
        'inertia.ssr.enabled' => false,
    ]);
});

/** @param array<string, ResponseSequence> $endpoints */
function fakeDeterrentCamera(array $endpoints): void
{
    Http::preventStrayRequests();
    Http::fake(array_map(fn (ResponseSequence $responses): Closure => fn (Request $request) => $request->hasHeader('Authorization')
        ? $responses($request)
        : Http::response('', 401, ['WWW-Authenticate' => 'Digest realm="camera", nonce="fixed", algorithm=MD5, qop="auth"']),
        $endpoints,
    ));
}

it('lets only the camera operator arm or disarm without contacting the camera', function (): void {
    $operator = User::factory()->create();
    $other = User::factory()->create();
    config(['deer.camera_control.operator_id' => $operator->id]);
    DeerCamera::factory()->create(['stream_key' => 'camera-01']);
    $action = route('deer.run-camera-test', ['action' => 'deterrent']);
    Http::preventStrayRequests();

    $this->actingAs($other)->postJson($action, ['enabled' => true])->assertForbidden();
    $this->actingAs($operator)->withoutVite()->get(route('deer.camera-test'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('deterrentArmed', false));
    $this->postJson($action, ['enabled' => true])->assertOk()->assertJsonPath('deterrentArmed', true);
    $this->postJson($action, ['enabled' => false])->assertOk()->assertJsonPath('deterrentArmed', false);
    Http::assertNothingSent();
});

it('queues one deterrent only for a fresh start from the armed camera', function (): void {
    $this->freezeTime();
    Bus::fake([RunDeerDeterrent::class, SaveDeerClip::class]);
    $camera = DeerCamera::factory()->create(['stream_key' => 'camera-01']);
    $other = DeerCamera::factory()->create(['stream_key' => 'camera-02']);
    $event = [
        'camera' => $camera->stream_key,
        'event_id' => (string) Str::uuid(),
        'type' => 'start',
        'observed_at' => now()->toIso8601String(),
        'confidence' => 0.9,
    ];
    $this->withToken('test-token')->postJson(route('deer.events'), $event)->assertNoContent();
    Bus::assertNotDispatched(RunDeerDeterrent::class);

    Deterrent::setArmed(true);
    $this->postJson(route('deer.events'), [...$event, 'event_id' => (string) Str::uuid(), 'observed_at' => now()->subMinute()->toIso8601String()])
        ->assertNoContent();
    $this->postJson(route('deer.events'), [...$event, 'event_id' => (string) Str::uuid(), 'camera' => $other->stream_key])
        ->assertNoContent();
    Bus::assertNotDispatched(RunDeerDeterrent::class);

    $event['event_id'] = (string) Str::uuid();
    $this->postJson(route('deer.events'), $event)->assertNoContent();
    $this->postJson(route('deer.events'), $event)->assertNoContent();
    $this->postJson(route('deer.events'), [...$event, 'type' => 'end'])->assertNoContent();

    $sighting = DeerSighting::query()->where('event_id', $event['event_id'])->sole();
    Bus::assertDispatchedTimes(RunDeerDeterrent::class, 1);
    Bus::assertDispatched(RunDeerDeterrent::class, fn (RunDeerDeterrent $job): bool => $job->sightingId === $sighting->id
        && $job->queue === 'deer-deterrents' && $job->connection === 'database');
    Bus::assertDispatchedTimes(SaveDeerClip::class, 1);
});

it('skips queued work from a previous arming session or a sighting that has ended', function (): void {
    $this->freezeTime();
    $camera = DeerCamera::factory()->create(['stream_key' => 'camera-01']);
    $open = DeerSighting::factory()->for($camera, 'camera')->create(['started_at' => now(), 'ended_at' => null]);
    $ended = DeerSighting::factory()->for($camera, 'camera')->create(['started_at' => now(), 'ended_at' => now()]);
    Deterrent::setArmed(true);
    $previous = Deterrent::armedSession();
    Deterrent::setArmed(false);
    Deterrent::setArmed(true);
    Http::preventStrayRequests();
    Bus::fake([RestoreDeerDeterrent::class]);

    $controls = app(CameraControls::class);
    (new RunDeerDeterrent($open->id, $previous))->handle($controls);
    (new RunDeerDeterrent($ended->id, Deterrent::armedSession()))->handle($controls);

    Http::assertNothingSent();
    Bus::assertNotDispatched(RestoreDeerDeterrent::class);
});

it('holds the white light for five seconds and plays the bark twice at full volume without replaying the job', function (): void {
    $this->freezeTime();
    Sleep::fake(syncWithCarbon: true);
    Bus::fake([RestoreDeerDeterrent::class]);
    $camera = DeerCamera::factory()->create(['stream_key' => 'camera-01']);
    $sighting = DeerSighting::factory()->for($camera, 'camera')->create([
        'event_id' => (string) Str::uuid(),
        'review_status' => 'unreviewed',
        'started_at' => now(),
        'ended_at' => null,
    ]);
    Deterrent::setArmed(true);
    $origin = 'http://192.0.2.1/ISAPI';
    $light = $origin.'/Image/channels/1/SupplementLight';
    $speaker = $origin.'/System/TwoWayAudio/channels/1';
    $audio = $origin.'/Event/triggers/notifications/AudioAlarm';
    $bark = $audio.'/13/test?format=json';
    $previousLight = '<SupplementLight><supplementLightMode>irLight</supplementLightMode><whiteLightBrightness>50</whiteLightBrightness></SupplementLight>';
    $previousSpeaker = '<TwoWayAudioChannel><speakerVolume>80</speakerVolume><microphoneVolume>40</microphoneVolume></TwoWayAudioChannel>';
    $accepted = '<ResponseStatus><statusCode>1</statusCode></ResponseStatus>';
    fakeDeterrentCamera([
        $light => Http::sequence()->push($previousLight)->push($accepted)->push($accepted),
        $speaker => Http::sequence()->push($previousSpeaker)->push($accepted)->push($accepted),
        $audio.'/customAudioInfo?format=json' => Http::sequence()->push(['CustomAudioInfo' => ['CustomAudioList' => [
            ['customAudioID' => 1, 'customAudioName' => 'Plants test dog bark'],
        ]]]),
        $bark => Http::sequence()->push(['statusCode' => 1])->push(['statusCode' => 1]),
    ]);

    $job = new RunDeerDeterrent($sighting->id, Deterrent::armedSession());
    $job->handle(app(CameraControls::class));
    $job->handle(app(CameraControls::class));

    $commands = Http::recorded(fn (Request $request): bool => $request->method() === 'PUT' && $request->hasHeader('Authorization'))
        ->values()->map(fn (array $call): Request => $call[0]);
    expect($commands->map(fn (Request $request): string => $request->url())->all())
        ->toBe([$light, $speaker, $bark, $bark, $speaker, $light]);
    expect($commands[0]->body())->toContain('<supplementLightMode>colorVuWhiteLight</supplementLightMode>');
    expect($commands[1]->body())->toContain('<speakerVolume>100</speakerVolume>');
    expect($commands[4]->body())->toBe($previousSpeaker);
    expect($commands[5]->body())->toBe($previousLight);
    Sleep::assertSequence([Sleep::for(1500)->milliseconds(), Sleep::for(1500)->milliseconds(), Sleep::for(2)->seconds()]);
    Bus::assertDispatchedTimes(RestoreDeerDeterrent::class, 1);
});

it('recovers saved camera settings without playing a sound after an interruption', function (): void {
    $origin = 'http://192.0.2.1/ISAPI';
    $light = 'deer:camera-01:deterrent-light-backup';
    $speaker = 'deer:camera-01:deterrent-speaker-backup';
    Cache::forever($light, '<SupplementLight><supplementLightMode>irLight</supplementLightMode></SupplementLight>');
    Cache::forever($speaker, '<TwoWayAudioChannel><speakerVolume>80</speakerVolume></TwoWayAudioChannel>');
    $accepted = '<ResponseStatus><statusCode>1</statusCode></ResponseStatus>';
    fakeDeterrentCamera([
        $origin.'/Image/channels/1/SupplementLight' => Http::sequence()->push($accepted),
        $origin.'/System/TwoWayAudio/channels/1' => Http::sequence()->push($accepted),
    ]);

    $job = new RestoreDeerDeterrent;
    $job->handle(app(CameraControls::class));
    $job->handle(app(CameraControls::class));

    expect(Cache::has($light))->toBeFalse();
    expect(Cache::has($speaker))->toBeFalse();
    expect(Http::recorded(fn (Request $request): bool => $request->hasHeader('Authorization')))->toHaveCount(2);
});
