<?php

use App\Deer\Fence;
use App\Jobs\RunDeerDeterrent;
use App\Jobs\SaveDeerClip;
use App\Jobs\SendDeerAlert;
use App\Jobs\SwitchDeerFence;
use App\Models\DeerCamera;
use App\Models\DeerSighting;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'deer.ingest_token' => 'test-token',
        'deer.telegram.enabled' => false,
        'deer.fence.url' => 'http://192.0.2.49',
        'deer.fence.timezone' => 'America/New_York',
        'deer.fence.starts_at' => '21:00',
        'deer.fence.ends_at' => '06:40',
        'deer.fence.human_cooldown_minutes' => 30,
        'deer.fence.max_on_seconds' => 120,
    ]);
});

function travelToLocal(string $time): void
{
    test()->travelTo(CarbonImmutable::parse($time, 'America/New_York'));
}

/** @return array<string, mixed> */
function deerEvent(string $type, array $overrides = []): array
{
    return [
        'camera' => 'camera-01',
        'event_id' => (string) Str::uuid(),
        'type' => $type,
        'observed_at' => now()->toIso8601String(),
        'confidence' => 0.9,
        ...$overrides,
    ];
}

it('turns the fence on for a fresh deer only during its night hours', function (string $localTime, bool $expected): void {
    Bus::fake([SwitchDeerFence::class, SaveDeerClip::class]);
    DeerCamera::factory()->create(['stream_key' => 'camera-01']);
    travelToLocal($localTime);

    $this->withToken('test-token')->postJson(route('deer.events'), deerEvent('start'))->assertNoContent();

    $expected
        ? Bus::assertDispatchedSync(SwitchDeerFence::class, fn (SwitchDeerFence $job): bool => $job->on)
        : Bus::assertNotDispatched(SwitchDeerFence::class);
})->with([
    'before the start' => ['2026-12-20 20:59', false],
    'at the start' => ['2026-12-20 21:00', true],
    'just before the end' => ['2026-12-21 06:39', true],
    'at the end' => ['2026-12-21 06:40', false],
    'midday' => ['2026-12-21 12:00', false],
]);

it('keeps the fence off without failing the event when a window time is mistyped', function (): void {
    Bus::fake([SwitchDeerFence::class, SaveDeerClip::class]);
    DeerCamera::factory()->create(['stream_key' => 'camera-01']);
    travelToLocal('2026-12-20 23:00');
    config(['deer.fence.ends_at' => '6.40']);

    $this->withToken('test-token')->postJson(route('deer.events'), deerEvent('start'))->assertNoContent();

    Bus::assertNotDispatched(SwitchDeerFence::class);
    expect(DeerSighting::query()->count())->toBe(1);
});

it('switches the plug as soon as the detector has its answer, and a plug failure does not fail the event', function (): void {
    travelToLocal('2026-12-20 23:00');
    Sleep::fake();
    Exceptions::fake();
    Bus::fake([SaveDeerClip::class]);
    DeerCamera::factory()->create(['stream_key' => 'camera-01']);
    Http::preventStrayRequests();
    Http::fake(['192.0.2.49/*' => Http::sequence()->pushFailedConnection()->pushFailedConnection()]);

    $this->withToken('test-token')->postJson(route('deer.events'), deerEvent('start'))->assertNoContent();

    Http::assertSentCount(2);
    Exceptions::assertReported(ConnectionException::class);
    expect(DeerSighting::query()->count())->toBe(1);
});

it('keeps the fence off for deer on other cameras, stale starts or when it is not set up', function (): void {
    Bus::fake([SwitchDeerFence::class, SaveDeerClip::class]);
    DeerCamera::factory()->create(['stream_key' => 'camera-01']);
    DeerCamera::factory()->create(['stream_key' => 'camera-02']);
    travelToLocal('2026-12-20 23:00');

    $this->withToken('test-token')->postJson(route('deer.events'), deerEvent('start', ['camera' => 'camera-02']))->assertNoContent();
    $this->postJson(route('deer.events'), deerEvent('start', ['observed_at' => now()->subMinute()->toIso8601String()]))->assertNoContent();
    config(['deer.fence.url' => '']);
    $this->postJson(route('deer.events'), deerEvent('start'))->assertNoContent();

    Bus::assertNotDispatched(SwitchDeerFence::class);
});

it('turns the fence off when a person is seen and keeps it off for the cooldown', function (): void {
    Bus::fake([SwitchDeerFence::class, SaveDeerClip::class]);
    DeerCamera::factory()->create(['stream_key' => 'camera-01']);
    travelToLocal('2026-12-20 23:00');

    $this->withToken('test-token')->postJson(route('deer.events'), deerEvent('person', ['confidence' => null]))->assertNoContent();
    Bus::assertDispatched(SwitchDeerFence::class, fn (SwitchDeerFence $job): bool => ! $job->on);

    $this->travel(29)->minutes();
    $this->postJson(route('deer.events'), deerEvent('start'))->assertNoContent();
    Bus::assertNotDispatched(SwitchDeerFence::class, fn (SwitchDeerFence $job): bool => $job->on);

    $this->travel(1)->minutes();
    $this->postJson(route('deer.events'), deerEvent('start'))->assertNoContent();
    Bus::assertDispatched(SwitchDeerFence::class, fn (SwitchDeerFence $job): bool => $job->on);
});

it('rejects a person report from an unknown camera', function (): void {
    $this->withToken('test-token')->postJson(route('deer.events'), deerEvent('person', ['camera' => 'camera-09']))->assertNotFound();

    expect(Fence::humanSeenAt())->toBeNull();
});

it('turns the fence off when the deer leaves', function (): void {
    Bus::fake([SwitchDeerFence::class, SaveDeerClip::class]);
    $camera = DeerCamera::factory()->create(['stream_key' => 'camera-01']);
    $sighting = DeerSighting::factory()->for($camera, 'camera')->create([
        'event_id' => (string) Str::uuid(),
        'started_at' => now()->subMinute(),
        'ended_at' => null,
    ]);

    $this->withToken('test-token')->postJson(route('deer.events'), deerEvent('end', ['event_id' => $sighting->event_id]))->assertNoContent();

    Bus::assertDispatched(SwitchDeerFence::class, fn (SwitchDeerFence $job): bool => ! $job->on);
});

it('sets the plug shutoff timer before powering on and schedules it off after the longest run', function (): void {
    travelToLocal('2026-12-20 23:00');
    Bus::fake([SwitchDeerFence::class]);
    Http::preventStrayRequests();
    Http::fake(['192.0.2.49/*' => Http::sequence()
        ->push(['PulseTime1' => ['Set' => 220, 'Remaining' => 220]])
        ->push(['POWER' => 'ON'])]);
    $sighting = DeerSighting::factory()->for(DeerCamera::factory()->create(['stream_key' => 'camera-01']), 'camera')
        ->create(['started_at' => now(), 'ended_at' => null]);

    (new SwitchDeerFence(true, $sighting->id))->handle(app(Fence::class));

    expect(Http::recorded()->map(fn (array $pair): string => $pair[0]->url())->all())->toBe([
        'http://192.0.2.49/cm?cmnd=PulseTime1%20220',
        'http://192.0.2.49/cm?cmnd=Power%20On',
    ]);
    Bus::assertDispatched(SwitchDeerFence::class, fn (SwitchDeerFence $job): bool => ! $job->on
        && $job->delay->equalTo(now()->addSeconds(120)));
});

it('leaves the fence off when the plug does not confirm its shutoff timer', function (): void {
    travelToLocal('2026-12-20 23:00');
    Bus::fake([SwitchDeerFence::class]);
    Http::preventStrayRequests();
    Http::fake(['192.0.2.49/*' => Http::response(['PulseTime1' => ['Set' => 0, 'Remaining' => 0]])]);
    $sighting = DeerSighting::factory()->for(DeerCamera::factory()->create(['stream_key' => 'camera-01']), 'camera')
        ->create(['started_at' => now(), 'ended_at' => null]);

    expect(fn () => (new SwitchDeerFence(true, $sighting->id))->handle(app(Fence::class)))->toThrow(RuntimeException::class);

    Http::assertSentCount(1);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'Power'));
});

it('sends a lost plug command once more and still turns the fence on', function (): void {
    travelToLocal('2026-12-20 23:00');
    Sleep::fake();
    Bus::fake([SwitchDeerFence::class]);
    Http::preventStrayRequests();
    Http::fake(['192.0.2.49/*' => Http::sequence()
        ->pushFailedConnection()
        ->push(['PulseTime1' => ['Set' => 220, 'Remaining' => 220]])
        ->pushFailedConnection()
        ->push(['POWER' => 'ON'])]);
    $sighting = DeerSighting::factory()->for(DeerCamera::factory()->create(['stream_key' => 'camera-01']), 'camera')
        ->create(['started_at' => now(), 'ended_at' => null]);

    (new SwitchDeerFence(true, $sighting->id))->handle(app(Fence::class));

    Http::assertSentCount(4);
    Bus::assertDispatched(SwitchDeerFence::class, fn (SwitchDeerFence $job): bool => ! $job->on);
});

it('leaves the fence off when the plug misses both tries', function (): void {
    travelToLocal('2026-12-20 23:00');
    Sleep::fake();
    Http::preventStrayRequests();
    Http::fake(['192.0.2.49/*' => Http::sequence()->pushFailedConnection()->pushFailedConnection()]);
    $sighting = DeerSighting::factory()->for(DeerCamera::factory()->create(['stream_key' => 'camera-01']), 'camera')
        ->create(['started_at' => now(), 'ended_at' => null]);

    expect(fn () => (new SwitchDeerFence(true, $sighting->id))->handle(app(Fence::class)))->toThrow(ConnectionException::class);

    Http::assertSentCount(2);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'Power'));
});

it('converts the run time to the plug timer format', function (int $seconds, int $pulseTime): void {
    expect(Fence::pulseTime($seconds))->toBe($pulseTime);
})->with([
    'tenths of a second up to 11 s' => [11, 110],
    'seconds plus 100 from 12 s' => [12, 112],
    'two minutes' => [120, 220],
]);

it('does not power on when a person was seen after the job was queued', function (): void {
    travelToLocal('2026-12-20 23:00');
    Http::preventStrayRequests();
    $sighting = DeerSighting::factory()->for(DeerCamera::factory()->create(['stream_key' => 'camera-01']), 'camera')
        ->create(['started_at' => now(), 'ended_at' => null]);
    Fence::recordHuman(CarbonImmutable::now());

    (new SwitchDeerFence(true, $sighting->id))->handle(app(Fence::class));

    Http::assertNothingSent();
});

it('fails the off job so it retries when the plug does not confirm', function (): void {
    Http::fake(['192.0.2.49/*' => Http::response(['POWER' => 'ON'])]);

    expect(fn () => (new SwitchDeerFence(false))->handle(app(Fence::class)))->toThrow(RuntimeException::class);
    expect((new SwitchDeerFence(false))->tries)->toBe(24);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'http://192.0.2.49/cm?cmnd=Power%20Off');
});

it('records people and other animals without turning on the fence, the deterrent or an alert', function (string $kind): void {
    Bus::fake();
    config(['deer.telegram.enabled' => true]);
    DeerCamera::factory()->create(['stream_key' => 'camera-01']);
    travelToLocal('2026-12-20 23:00');
    $visit = deerEvent('start', ['kind' => $kind, 'trigger_rule' => 'two_at_65']);

    $this->withToken('test-token')->postJson(route('deer.events'), $visit)->assertNoContent();
    $this->postJson(route('deer.events'), [...$visit, 'type' => 'end'])->assertNoContent();

    expect(DeerSighting::sole())->kind->toBe($kind)->alert_status->toBe('skipped')->clip_status->toBe('pending');
    Bus::assertDispatchedTimes(SaveDeerClip::class, 1);
    Bus::assertNotDispatched(SwitchDeerFence::class);
    Bus::assertNotDispatched(SendDeerAlert::class);
    Bus::assertNotDispatched(RunDeerDeterrent::class);
})->with(['person', 'animal']);

it('triggers once when an open animal visit turns out to be a deer', function (): void {
    Bus::fake([SaveDeerClip::class, SendDeerAlert::class]);
    Http::fake([
        '192.0.2.49/cm?cmnd=PulseTime1*' => Http::response(['PulseTime1' => ['Set' => 220, 'Remaining' => 220]]),
        '192.0.2.49/cm?cmnd=Power*' => Http::response(['POWER' => 'ON']),
    ]);
    config(['deer.telegram.enabled' => true]);
    DeerCamera::factory()->create(['stream_key' => 'camera-01']);
    travelToLocal('2026-12-20 23:00');
    $startedAt = now()->toImmutable();
    $visit = deerEvent('start', ['kind' => 'animal', 'trigger_rule' => 'two_at_65', 'frames' => [
        ['observed_at' => now()->toIso8601String(), 'deer_confidence' => 0, 'classifications' => []],
        ['observed_at' => now()->toIso8601String(), 'deer_confidence' => 0, 'classifications' => []],
    ]]);
    $this->withToken('test-token')->postJson(route('deer.events'), $visit)->assertNoContent();
    Http::assertNothingSent();

    $this->travel(40)->seconds();
    $deer = [...$visit, 'kind' => 'deer', 'trigger_rule' => 'one_at_90', 'observed_at' => now()->toIso8601String(), 'frames' => [
        ['observed_at' => now()->toIso8601String(), 'deer_confidence' => 0.95, 'classifications' => []],
    ]];
    $this->postJson(route('deer.events'), $deer)->assertNoContent();
    Http::assertSentCount(2);
    $this->postJson(route('deer.events'), $deer)->assertNoContent();

    $sighting = DeerSighting::sole();
    expect($sighting)->kind->toBe('deer')->alert_status->toBe('pending')
        ->and($sighting->started_at->equalTo($startedAt))->toBeTrue()
        ->and($sighting->frames()->pluck('deer_confidence')->all())->toBe([0.95]);
    Bus::assertDispatchedTimes(SendDeerAlert::class, 1);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), 'Power%20On'));
});

it('never turns a deer or person sighting into another kind', function (string $kind, string $later): void {
    Bus::fake();
    DeerCamera::factory()->create(['stream_key' => 'camera-01']);
    $visit = deerEvent('start', ['kind' => $kind]);

    $this->withToken('test-token')->postJson(route('deer.events'), $visit)->assertNoContent();
    $this->postJson(route('deer.events'), [...$visit, 'kind' => $later])->assertNoContent();

    expect(DeerSighting::sole()->kind)->toBe($kind);
})->with([['deer', 'person'], ['deer', 'animal'], ['person', 'deer']]);

it('rejects a sighting of an unknown kind', function (): void {
    DeerCamera::factory()->create(['stream_key' => 'camera-01']);

    $this->withToken('test-token')->postJson(route('deer.events'), deerEvent('start', ['kind' => 'ghost']))
        ->assertUnprocessable()->assertInvalid('kind');
});
