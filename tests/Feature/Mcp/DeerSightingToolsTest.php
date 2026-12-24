<?php

use App\Jobs\SaveDeerClip;
use App\Mcp\Servers\DeerServer;
use App\Mcp\Tools\DeerActivitySummary;
use App\Mcp\Tools\DeerArchiveCoverage;
use App\Mcp\Tools\DeleteDeerClip;
use App\Mcp\Tools\GetDeerSighting;
use App\Mcp\Tools\ListDeerSightings;
use App\Mcp\Tools\RecordMissedSighting;
use App\Mcp\Tools\ReviewDeerSighting;
use App\Models\DeerCamera;
use App\Models\DeerSighting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('lists matching sightings newest first and reports when more remain', function (): void {
    $this->travelTo('2026-12-08 12:00:00');
    DeerSighting::factory()->count(3)->sequence(
        ['started_at' => '2026-12-08 01:00:00', 'confidence' => 0.95],
        ['started_at' => '2026-12-08 03:00:00', 'confidence' => 0.91],
        ['started_at' => '2026-12-08 02:00:00', 'confidence' => 0.6],
    )->create();
    DeerSighting::factory()->create(['started_at' => '2026-12-08 04:00:00', 'review_status' => 'confirmed']);

    $response = DeerServer::tool(ListDeerSightings::class, [
        'review_status' => 'unreviewed',
        'min_confidence' => 0.9,
        'per_page' => 1,
    ]);

    $response->assertOk()->assertStructuredContentPaths([
        'sightings.0.started_at' => '2026-12-08T03:00:00+00:00',
        'page' => 1,
        'has_more' => true,
    ])->assertStructuredContentCount(1, 'sightings');
});

it('shows a sighting with its clip link and only the training photos taken during it', function (): void {
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'deer-frames-'.Str::uuid();
    config(['deer.training_frames_path' => $directory]);

    try {
        $camera = DeerCamera::factory()->create(['stream_key' => 'camera-01']);
        $sighting = DeerSighting::factory()->for($camera, 'camera')->create([
            'started_at' => '2026-12-07 03:15:00',
            'ended_at' => '2026-12-07 03:16:00',
            'clip_status' => 'ready',
            'clip_bytes' => 2048,
        ]);
        File::ensureDirectoryExists("{$directory}/camera-01/2026-12-07");
        File::put("{$directory}/camera-01/2026-12-07/camera-01_20261207T031522_480_deer.jpg", 'JPEG');
        File::put("{$directory}/camera-01/2026-12-07/camera-01_20261207T032000_000_deer.jpg", 'JPEG');
        File::put("{$directory}/camera-01/2026-12-07/frames.jsonl", implode("\n", [
            '{"file": "camera-01_20261207T031522_480_deer.jpg", "camera": "camera-01", "observed_at": "2026-12-07T03:15:22.480000+00:00", "kind": "deer", "guesses": []}',
            '{"file": "camera-01_20261207T032000_000_deer.jpg", "camera": "camera-01", "observed_at": "2026-12-07T03:20:00+00:00", "kind": "deer", "guesses": []}',
        ])."\n");

        $response = DeerServer::tool(GetDeerSighting::class, ['id' => $sighting->id]);

        $response->assertOk()->assertStructuredContentPaths([
            'clip.url' => route('deer.clip', $sighting),
            'training_frames.0.file' => 'camera-01_20261207T031522_480_deer.jpg',
        ])->assertStructuredContentCount(1, 'training_frames');
    } finally {
        File::deleteDirectory($directory);
    }
});

it('lists only deer unless another kind is asked for', function (): void {
    [$deer, $person] = DeerSighting::factory()->count(2)->sequence(['kind' => 'deer'], ['kind' => 'person'])->create()->all();

    DeerServer::tool(ListDeerSightings::class, [])->assertStructuredContentCount(1, 'sightings')
        ->assertStructuredContentPath('sightings.0.id', $deer->id);
    DeerServer::tool(ListDeerSightings::class, ['kind' => 'person'])->assertStructuredContentCount(1, 'sightings')
        ->assertStructuredContentPath('sightings.0.id', $person->id);
    DeerServer::tool(DeerActivitySummary::class, [])->assertStructuredContentPath('total', 1);
});

it('reports an unknown sighting as an error', function (): void {
    DeerServer::tool(GetDeerSighting::class, ['id' => 999])->assertHasErrors(['There is no deer sighting 999.']);
});

it('records a review of a detected sighting', function (): void {
    $sighting = DeerSighting::factory()->create();

    $response = DeerServer::tool(ReviewDeerSighting::class, ['id' => $sighting->id, 'review_status' => 'false-positive']);

    $response->assertOk()->assertStructuredContentPath('review_status', 'false-positive');
    expect($sighting->refresh()->review_status)->toBe('false-positive');
});

it('refuses to review a sighting entered by hand', function (): void {
    $sighting = DeerSighting::factory()->create(['review_status' => 'manual']);

    $response = DeerServer::tool(ReviewDeerSighting::class, ['id' => $sighting->id, 'review_status' => 'confirmed']);

    $response->assertHasErrors(['entered manually']);
    expect($sighting->refresh()->review_status)->toBe('manual');
});

it('records a missed deer on the first camera and queues its clip', function (): void {
    $camera = DeerCamera::factory()->create();
    Bus::fake([SaveDeerClip::class]);

    $response = DeerServer::tool(RecordMissedSighting::class, [
        'started_at' => now()->subMinutes(10)->toIso8601String(),
        'ended_at' => now()->subMinutes(9)->toIso8601String(),
    ]);

    $response->assertOk()->assertStructuredContentPath('review_status', 'manual');
    expect(DeerSighting::sole())->deer_camera_id->toBe($camera->id)->alert_status->toBe('skipped');
    Bus::assertDispatchedTimes(SaveDeerClip::class, 1);
});

it('rejects a missed deer older than the 48 hour archive', function (): void {
    DeerCamera::factory()->create();
    Bus::fake([SaveDeerClip::class]);

    $response = DeerServer::tool(RecordMissedSighting::class, [
        'started_at' => now()->subHours(49)->toIso8601String(),
        'ended_at' => now()->subHours(48)->toIso8601String(),
    ]);

    $response->assertHasErrors(['started at']);
    expect(DeerSighting::query()->count())->toBe(0);
    Bus::assertNotDispatched(SaveDeerClip::class);
});

it('deletes a saved clip but keeps the sighting', function (): void {
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'deer-'.Str::uuid();
    File::ensureDirectoryExists($directory);
    config(['deer.clips_path' => $directory]);

    try {
        $sighting = DeerSighting::factory()->create(['clip_status' => 'ready', 'clip_bytes' => 3]);
        File::put($sighting->clipPath(), 'MP4');

        $response = DeerServer::tool(DeleteDeerClip::class, ['id' => $sighting->id]);

        $response->assertOk()->assertStructuredContentPath('clip_status', 'deleted');
        expect($sighting->refresh())->clip_status->toBe('deleted')->clip_bytes->toBeNull();
        expect(is_file($sighting->clipPath()))->toBeFalse();
    } finally {
        File::deleteDirectory($directory);
    }
});

it('reports a sighting without a saved clip instead of deleting', function (): void {
    $sighting = DeerSighting::factory()->create(['clip_status' => 'pending']);

    DeerServer::tool(DeleteDeerClip::class, ['id' => $sighting->id])->assertHasErrors(['has no saved clip']);
    expect($sighting->refresh()->clip_status)->toBe('pending');
});

it('summarizes activity by local hour and false-positive rate per trigger rule', function (): void {
    DeerSighting::factory()->count(4)->sequence(
        ['started_at' => '2026-12-07 08:10:00', 'trigger_rule' => 'two_at_75', 'review_status' => 'confirmed', 'confidence' => 0.95],
        ['started_at' => '2026-12-07 08:40:00', 'trigger_rule' => 'two_at_75', 'review_status' => 'false-positive', 'confidence' => 0.82],
        ['started_at' => '2026-12-07 09:05:00', 'trigger_rule' => 'two_at_75', 'review_status' => 'confirmed', 'confidence' => 0.88],
        ['started_at' => '2026-12-07 09:30:00', 'trigger_rule' => null, 'review_status' => 'manual', 'confidence' => null],
    )->create();

    $response = DeerServer::tool(DeerActivitySummary::class, [
        'from' => '2026-12-07T00:00:00Z',
        'to' => '2026-12-08T00:00:00Z',
        'timezone' => 'America/New_York',
    ]);

    $response->assertOk()->assertStructuredContentPaths([
        'total' => 4,
        'per_hour.3' => 2,
        'per_hour.4' => 2,
        'per_day' => ['2026-12-07' => 4],
        'by_trigger_rule.two_at_75.false_positive_rate' => 0.333,
        'confidence.80_to_90_percent' => 2,
    ]);
});

it('lists archive gaps for the first camera', function (): void {
    DeerCamera::factory()->create(['stream_key' => 'camera-01']);
    Http::preventStrayRequests();
    Http::fake(['http://127.0.0.1:19996/list*' => Http::response([
        ['start' => '2026-12-08T10:00:00Z', 'duration' => 600],
        ['start' => '2026-12-08T10:30:00Z', 'duration' => 300],
    ])]);

    $response = DeerServer::tool(DeerArchiveCoverage::class, [
        'from' => '2026-12-08T10:00:00Z',
        'to' => '2026-12-08T11:00:00Z',
    ]);

    $response->assertOk()->assertStructuredContentPaths([
        'recorded_seconds' => 900,
        'gaps' => [['start' => '2026-12-08T10:10:00+00:00', 'end' => '2026-12-08T10:30:00+00:00']],
    ]);
});

it('reports an unreachable camera archive as an error', function (): void {
    DeerCamera::factory()->create();
    Http::preventStrayRequests();
    Http::fake(['http://127.0.0.1:19996/list*' => Http::failedConnection()]);

    DeerServer::tool(DeerArchiveCoverage::class)->assertHasErrors(['not reachable']);
});
