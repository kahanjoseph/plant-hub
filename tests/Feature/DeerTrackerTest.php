<?php

use App\Deer\Archive;
use App\Jobs\SaveDeerClip;
use App\Jobs\SendDeerAlert;
use App\Models\DeerCamera;
use App\Models\DeerSighting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\FakeProcessResult;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    config(['deer.ingest_token' => 'test-token']);
});

it('allows verified accounts to access Deer by default and requires verification for private footage and reviews', function (): void {
    $camera = DeerCamera::factory()->create();
    $sighting = DeerSighting::factory()->for($camera, 'camera')->create(['trigger_rule' => 'two_at_75']);
    $this->get(route('deer.index'))->assertRedirect(route('login'));

    $this->actingAs(User::factory()->unverified()->create());
    $verification = route('verification.notice');
    $this->get(route('deer.index'))->assertRedirect($verification);
    $this->get(route('deer.archive', $camera))->assertRedirect($verification);
    $this->get(route('deer.clip', $sighting))->assertRedirect($verification);
    $this->patch(route('deer.review', $sighting), ['review_status' => 'false-positive'])->assertRedirect($verification);

    Http::fake(['http://127.0.0.1:19996/list*' => Http::response([])]);
    $this->actingAs(User::factory()->create())
        ->withoutVite()->get(route('deer.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('deer/Index')->where('camera.id', $camera->id)->has('sightings.data', 1)
            ->where('sightings.data.0.trigger_rule', 'two_at_75'));
});

it('serves the live player and media only to verified accounts', function (): void {
    $camera = DeerCamera::factory()->create(['stream_key' => 'camera-01']);
    $playlist = route('deer.live', ['camera' => $camera, 'asset' => 'index.m3u8']);
    $session = (string) Str::uuid();
    Http::preventStrayRequests();
    Http::fake([
        'http://127.0.0.1:18888/camera-01/' => Http::response('<video></video>'),
        'http://127.0.0.1:18888/camera-01/index.m3u8?cookieCheck=1' => Http::response('#EXTM3U'),
        'http://127.0.0.1:18888/camera-01/video_seg0.mp4?session='.$session => Http::response('MP4'),
    ]);

    $this->get($playlist)->assertRedirect(route('login'));
    $this->actingAs(User::factory()->unverified()->create())
        ->get($playlist)->assertRedirect(route('verification.notice'));
    Http::assertNothingSent();

    $this->actingAs(User::factory()->create())
        ->get(route('deer.live', ['camera' => $camera, 'asset' => 'player']))
        ->assertOk()->assertHeader('X-Frame-Options', 'SAMEORIGIN')->assertSee('<video>', false);

    $media = $this->get($playlist)->assertOk()->assertHeader('Content-Type', 'application/vnd.apple.mpegurl');
    expect($media->headers->hasCacheControlDirective('no-store'))->toBeTrue();
    $this->get(route('deer.live', ['camera' => $camera, 'asset' => 'video_seg0.mp4', 'session' => $session, 'ignored' => '1']))
        ->assertOk()->assertHeader('Content-Type', 'video/mp4')->assertSee('MP4');
    $this->get(route('deer.live', ['camera' => $camera, 'asset' => 'secrets.json']))->assertNotFound();
    Http::assertSentCount(3);
});

it('reports a live relay outage without redirecting the browser upstream', function (): void {
    $camera = DeerCamera::factory()->create(['stream_key' => 'camera-01']);
    $playlist = route('deer.live', ['camera' => $camera, 'asset' => 'index.m3u8']);
    Http::preventStrayRequests();
    Http::fake(['http://127.0.0.1:18888/camera-01/index.m3u8?cookieCheck=1' => Http::failedConnection()]);

    $this->actingAs(User::factory()->create())->get($playlist)->assertStatus(503);
});

it('serves a complete indexed archive segment with its byte length', function (): void {
    $this->travelTo(now()->parse('2026-11-19 15:00:00 UTC'));
    $camera = DeerCamera::factory()->create(['stream_key' => 'camera-01']);
    $media = 'sample indexed MP4 bytes';
    Http::preventStrayRequests();
    Http::fake([
        'http://127.0.0.1:19996/get?path=camera-01&start=2026-11-19T04%3A10%3A13.887155%2B00%3A00&duration=29.375&format=mp4' => Http::response($media),
    ]);

    $response = $this->actingAs(User::factory()->create())->get(route('deer.archive', [
        'camera' => $camera,
        'start' => '2026-11-19T04:10:13.887155Z',
        'duration' => 29.375,
    ]));

    $response->assertOk()
        ->assertHeader('Content-Type', 'video/mp4')
        ->assertHeader('Content-Length', (string) strlen($media))
        ->assertStreamedContent($media);
    expect($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
});

it('reports an empty upstream archive segment as unavailable', function (): void {
    $this->freezeTime();
    $camera = DeerCamera::factory()->create(['stream_key' => 'camera-01']);
    Http::preventStrayRequests();
    Http::fake(['http://127.0.0.1:19996/get?*' => Http::response('')]);

    $this->actingAs(User::factory()->create())->get(route('deer.archive', [
        'camera' => $camera,
        'start' => now()->subMinute()->toIso8601String(),
    ]))->assertServiceUnavailable();
});

it('serves a private camera scan for a verified account', function (): void {
    $this->travelTo(now()->parse('2026-11-19 15:00:00 UTC'));
    $camera = DeerCamera::factory()->create(['stream_key' => 'camera-01']);
    $media = 'sample keyframe-only MP4 bytes';
    Process::fake(function (PendingProcess $process) use ($media): FakeProcessResult {
        file_put_contents($process->command[array_key_last($process->command)], $media);

        return Process::result();
    });
    $url = route('deer.archive', [
        'camera' => $camera,
        'start' => '2026-11-19T04:10:13.887155Z',
        'duration' => 60,
        'scan' => 1,
    ]);

    $this->get($url)->assertRedirect(route('login'));
    Process::assertNothingRan();

    $response = $this->actingAs(User::factory()->create())->get($url)
        ->assertOk()
        ->assertHeader('Content-Type', 'video/mp4')
        ->assertHeader('Content-Length', (string) strlen($media))
        ->assertStreamedContent($media);
    expect($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
    Process::assertRan(fn (PendingProcess $process): bool => in_array(
        'http://127.0.0.1:19996/get?path=camera-01&start=2026-11-19T04%3A10%3A13.887155%2B00%3A00&duration=60&format=fmp4',
        $process->command,
        true,
    ));
});

it('rejects an oversized scan before starting the conversion', function (): void {
    $this->freezeTime();
    $camera = DeerCamera::factory()->create();
    Process::fake();

    $this->actingAs(User::factory()->create())->getJson(route('deer.archive', [
        'camera' => $camera,
        'start' => now()->subMinutes(2)->toIso8601String(),
        'duration' => 120,
        'scan' => 1,
    ]))->assertUnprocessable()->assertInvalid('duration');

    Process::assertNothingRan();
});

it('opens one sighting, enqueues one alert and closes the same sighting on repeat deliveries', function (): void {
    Bus::fake();
    config(['deer.telegram.enabled' => true]);
    $camera = DeerCamera::factory()->create();
    $start = now()->subSeconds(3)->startOfSecond();
    $event = [
        'camera' => $camera->stream_key,
        'event_id' => (string) Str::uuid(),
        'type' => 'start',
        'observed_at' => $start->toIso8601String(),
        'confidence' => 0.9,
        'trigger_rule' => 'one_at_85_one_at_65',
    ];

    $this->postJson(route('deer.events'), $event)->assertForbidden();
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.5'])
        ->withToken('test-token')->postJson(route('deer.events'), $event)->assertForbidden();
    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
        ->postJson(route('deer.events'), [...$event, 'trigger_rule' => 'unknown'])
        ->assertUnprocessable()->assertInvalid('trigger_rule');
    $this->assertDatabaseCount('deer_sightings', 0);

    $this->postJson(route('deer.events'), $event)->assertNoContent();
    $this->postJson(route('deer.events'), [...$event, 'trigger_rule' => 'two_at_75'])->assertNoContent();

    $sighting = DeerSighting::sole();
    expect($sighting->ended_at)->toBeNull();
    Bus::assertDispatchedTimes(SendDeerAlert::class, 1);

    $event['type'] = 'end';
    $event['observed_at'] = $start->addSeconds(2)->toIso8601String();
    $this->postJson(route('deer.events'), $event)->assertNoContent();
    $this->postJson(route('deer.events'), $event)->assertNoContent();

    expect($sighting->refresh()->ended_at->toIso8601String())->toBe($event['observed_at']);
    expect($sighting->clip_status)->toBe('pending');
    expect($sighting->trigger_rule)->toBe('one_at_85_one_at_65');
    Bus::assertDispatchedTimes(SaveDeerClip::class, 1);
    $this->assertDatabaseCount('deer_sightings', 1);
});

it('links a sighting to the frames that triggered it and shows their images only to verified accounts', function (): void {
    Bus::fake();
    Http::fake(['http://127.0.0.1:19996/list*' => Http::response([])]);
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'deer-'.Str::uuid();
    config(['deer.sighting_frames_path' => $directory]);
    $camera = DeerCamera::factory()->create();
    $event = [
        'camera' => $camera->stream_key,
        'event_id' => (string) Str::uuid(),
        'type' => 'start',
        'observed_at' => '2026-12-23T03:11:34.410+00:00',
        'confidence' => 0.86,
        'trigger_rule' => 'one_at_85_one_at_65',
        'frames' => [
            ['observed_at' => '2026-12-23T03:11:34.410+00:00', 'deer_confidence' => 0.7, 'classifications' => [['label' => 'a;;;;;;blank', 'score' => 0.2]]],
            ['observed_at' => '2026-12-23T03:11:35.910+00:00', 'deer_confidence' => 0.86, 'classifications' => []],
        ],
    ];

    try {
        $this->withToken('test-token')->postJson(route('deer.events'), $event)->assertNoContent();
        $this->withToken('test-token')->postJson(route('deer.events'), $event)->assertNoContent();
        $this->assertDatabaseCount('deer_sighting_frames', 2);
        $sighting = DeerSighting::sole();
        File::ensureDirectoryExists($directory.'/'.$event['event_id']);
        File::put($directory.'/'.$event['event_id'].'/1.jpg', 'JPEG');

        $image = route('deer.frame', ['sighting' => $sighting, 'frame' => 1]);
        $this->flushHeaders()->get($image)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->unverified()->create())->get($image)->assertRedirect(route('verification.notice'));

        $this->actingAs(User::factory()->create())->get($image)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get(route('deer.frame', ['sighting' => $sighting, 'frame' => 2]))->assertNotFound();
        $this->get(route('deer.frame', ['sighting' => DeerSighting::factory()->create(), 'frame' => 1]))->assertNotFound();
        $this->withoutVite()->get(route('deer.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('sightings.data.0.frames.0.deer_confidence', 0.7)
            ->where('sightings.data.0.frames.0.guesses.0.label', 'a;;;;;;blank')
            ->where('sightings.data.0.frames.0.has_image', true)
            ->where('sightings.data.0.frames.1.has_image', false));
    } finally {
        File::deleteDirectory($directory);
    }
});

it('records delayed detections without sending a stale alert', function (): void {
    Bus::fake();
    config(['deer.telegram.enabled' => true]);
    $camera = DeerCamera::factory()->create();
    $this->withToken('test-token')->postJson(route('deer.events'), [
        'camera' => $camera->stream_key,
        'event_id' => (string) Str::uuid(),
        'type' => 'start',
        'observed_at' => now()->subMinute()->toIso8601String(),
        'confidence' => 0.9,
    ])->assertNoContent();

    expect(DeerSighting::sole()->alert_status)->toBe('skipped');
    expect(DeerSighting::sole()->trigger_rule)->toBeNull();
    Bus::assertNotDispatched(SendDeerAlert::class);
});

it('claims a Telegram alert once and leaves uncertain delivery visible', function (): void {
    config([
        'deer.telegram.enabled' => true,
        'deer.telegram.token' => 'test-bot',
        'deer.telegram.chat_id' => '123',
    ]);
    Http::fake(['https://api.telegram.org/*' => Http::failedConnection()]);
    $sighting = DeerSighting::factory()->create([
        'started_at' => now(),
        'ended_at' => null,
        'alert_status' => 'pending',
    ]);

    $job = new SendDeerAlert($sighting->id);
    $job->handle();
    $job->handle();

    Http::assertSentCount(1);
    expect($sighting->refresh()->alert_status)->toBe('unknown');
});

it('can save a missed deer without alerting and correct a false positive', function (): void {
    Bus::fake();
    $camera = DeerCamera::factory()->create();
    $this->actingAs(User::factory()->create());
    $this->post(route('deer.store'), [
        'camera_id' => $camera->id,
        'started_at' => now()->subMinute()->toIso8601String(),
        'ended_at' => now()->subSeconds(20)->toIso8601String(),
    ])->assertRedirect();

    expect(DeerSighting::sole()->review_status)->toBe('manual');
    expect(DeerSighting::sole()->alert_status)->toBe('skipped');
    Bus::assertDispatchedTimes(SaveDeerClip::class, 1);
    Bus::assertNotDispatched(SendDeerAlert::class);

    $sighting = DeerSighting::factory()->for($camera, 'camera')->create();
    $this->patch(route('deer.review', $sighting), ['review_status' => 'false-positive'])->assertRedirect();
    expect($sighting->refresh()->review_status)->toBe('false-positive');
});

it('saves a sighting clip by copying the archived camera video', function (): void {
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'deer-'.Str::uuid();
    config(['deer.clips_path' => $directory, 'deer.reserve_bytes' => 0]);
    $camera = DeerCamera::factory()->create(['stream_key' => 'camera-01']);
    $sighting = DeerSighting::factory()->for($camera, 'camera')->create([
        'started_at' => '2026-12-06 06:38:56',
        'ended_at' => '2026-12-06 06:40:51',
    ]);
    $media = 'sighting MP4 bytes';
    Http::preventStrayRequests();
    Http::fake([
        'http://127.0.0.1:19996/list?*' => Http::response([
            ['start' => '2026-12-06T06:38:51Z', 'duration' => 125],
        ]),
    ]);
    Process::fake(function (PendingProcess $process) use ($media): FakeProcessResult {
        File::put($process->command[array_key_last($process->command)], $media);

        return Process::result();
    });

    try {
        (new SaveDeerClip($sighting->id))->handle(app(Archive::class));

        Process::assertRan(function (PendingProcess $process): bool {
            $videoCodecOption = array_search('-c:v', $process->command, true);

            return $videoCodecOption !== false && $process->command[$videoCodecOption + 1] === 'copy';
        });
        Http::assertSentCount(1);
        $this->assertDatabaseHas('deer_sightings', [
            'id' => $sighting->id,
            'clip_status' => 'ready',
            'clip_bytes' => strlen($media),
        ]);
        expect($sighting->refresh()->clipStartedAt()->toIso8601String())->toBe('2026-12-06T06:38:51+00:00');
        expect(File::get($sighting->clipPath()))->toBe($media);
    } finally {
        File::deleteDirectory($directory);
    }
});

it('serves a saved clip after the archive expires and deletes only the clip on request', function (): void {
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'deer-'.Str::uuid();
    File::ensureDirectoryExists($directory);
    config(['deer.clips_path' => $directory]);

    try {
        $sighting = DeerSighting::factory()->create([
            'started_at' => now()->subDays(3),
            'ended_at' => now()->subDays(3)->addMinute(),
            'clip_status' => 'ready',
            'clip_bytes' => 3,
        ]);
        File::put($sighting->clipPath(), 'MP4');

        $this->actingAs(User::factory()->create());
        $this->get(route('deer.clip', $sighting))->assertOk()->assertHeader('Content-Type', 'video/mp4');
        $this->delete(route('deer.delete-clip', $sighting))->assertRedirect();
        $this->get(route('deer.clip', $sighting))->assertNotFound();
        expect($sighting->refresh()->clip_status)->toBe('deleted');
        expect($sighting->clip_bytes)->toBeNull();
        expect(is_file($sighting->clipPath()))->toBeFalse();
    } finally {
        File::deleteDirectory($directory);
    }
});

it('lists every kind of sighting and filters by one', function (): void {
    Http::fake(['http://127.0.0.1:19996/list*' => Http::response([])]);
    $camera = DeerCamera::factory()->create();
    DeerSighting::factory()->for($camera, 'camera')->count(3)->sequence(['kind' => 'deer'], ['kind' => 'person'], ['kind' => 'animal'])->create();
    $this->actingAs(User::factory()->create())->withoutVite();

    $this->get(route('deer.index'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('kind', null)->has('sightings.data', 3));
    $this->get(route('deer.index', ['kind' => 'person']))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('kind', 'person')->has('sightings.data', 1)->where('sightings.data.0.kind', 'person'));
});

it('keeps the filter when paging through sightings', function (): void {
    Http::fake(['http://127.0.0.1:19996/list*' => Http::response([])]);
    DeerSighting::factory()->for(DeerCamera::factory(), 'camera')->count(21)->create(['kind' => 'animal']);

    $this->actingAs(User::factory()->create())->withoutVite()->get(route('deer.index', ['kind' => 'animal']))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('sightings.next_page_url', fn (string $url): bool => str_contains($url, 'kind=animal')));
});

it('can change the type of any sighting', function (string $from, string $to, string $status, string $expectedStatus): void {
    $sighting = DeerSighting::factory()->create(['kind' => $from, 'review_status' => $status]);

    $this->actingAs(User::factory()->create())
        ->patch(route('deer.review', $sighting), ['review_status' => 'confirmed', 'kind' => $to])->assertRedirect();

    expect($sighting->refresh())->kind->toBe($to)->review_status->toBe($expectedStatus);
})->with([
    'an animal to a deer' => ['animal', 'deer', 'unreviewed', 'confirmed'],
    'a deer to a person' => ['deer', 'person', 'unreviewed', 'confirmed'],
    'a false alarm to an animal' => ['deer', 'animal', 'false-positive', 'confirmed'],
    'one entered by hand' => ['deer', 'person', 'manual', 'manual'],
]);

it('drops the oldest clip of a person, never a deer, when those clips fill their share', function (): void {
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'deer-'.Str::uuid();
    config(['deer.clips_path' => $directory, 'deer.reserve_bytes' => 0, 'deer.activity_clip_budget_bytes' => 100]);
    $camera = DeerCamera::factory()->create(['stream_key' => 'camera-01']);
    [$deer, $oldest, $newer] = DeerSighting::factory()->for($camera, 'camera')->count(3)->sequence(
        ['kind' => 'deer', 'started_at' => '2026-12-01 01:00:00'],
        ['kind' => 'person', 'started_at' => '2026-12-02 01:00:00'],
        ['kind' => 'animal', 'started_at' => '2026-12-03 01:00:00'],
    )->create(['clip_status' => 'ready', 'clip_bytes' => 60])->all();
    $sighting = DeerSighting::factory()->for($camera, 'camera')->create([
        'kind' => 'person', 'started_at' => '2026-12-06 06:38:56', 'ended_at' => '2026-12-06 06:40:51',
    ]);
    Http::fake(['http://127.0.0.1:19996/list?*' => Http::response([['start' => '2026-12-06T06:38:51Z', 'duration' => 125]])]);
    Process::fake(function (PendingProcess $process): FakeProcessResult {
        File::put($process->command[array_key_last($process->command)], 'MP4');

        return Process::result();
    });

    try {
        (new SaveDeerClip($sighting->id))->handle(app(Archive::class));

        expect($oldest->refresh()->clip_status)->toBe('deleted')
            ->and($newer->refresh()->clip_status)->toBe('ready')
            ->and($deer->refresh()->clip_status)->toBe('ready')
            ->and($sighting->refresh()->clip_status)->toBe('ready');
    } finally {
        File::deleteDirectory($directory);
    }
});
