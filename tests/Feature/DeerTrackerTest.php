<?php

use App\Jobs\SaveDeerClip;
use App\Jobs\SendDeerAlert;
use App\Models\DeerCamera;
use App\Models\DeerSighting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    config(['deer.ingest_token' => 'test-token']);
});

it('allows verified accounts to access Deer by default and requires verification for private footage and reviews', function (): void {
    $camera = DeerCamera::factory()->create();
    $sighting = DeerSighting::factory()->for($camera, 'camera')->create();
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
            ->component('deer/Index')->where('camera.id', $camera->id)->has('sightings.data', 1));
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
    ];

    $this->postJson(route('deer.events'), $event)->assertForbidden();
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.5'])
        ->withToken('test-token')->postJson(route('deer.events'), $event)->assertForbidden();
    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
        ->postJson(route('deer.events'), $event)->assertNoContent();
    $this->postJson(route('deer.events'), $event)->assertNoContent();

    $sighting = DeerSighting::sole();
    expect($sighting->ended_at)->toBeNull();
    Bus::assertDispatchedTimes(SendDeerAlert::class, 1);

    $event['type'] = 'end';
    $event['observed_at'] = $start->addSeconds(2)->toIso8601String();
    $this->postJson(route('deer.events'), $event)->assertNoContent();
    $this->postJson(route('deer.events'), $event)->assertNoContent();

    expect($sighting->refresh()->ended_at->toIso8601String())->toBe($event['observed_at']);
    expect($sighting->clip_status)->toBe('pending');
    Bus::assertDispatchedTimes(SaveDeerClip::class, 1);
    $this->assertDatabaseCount('deer_sightings', 1);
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
