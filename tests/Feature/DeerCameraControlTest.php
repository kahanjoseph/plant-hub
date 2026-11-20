<?php

use App\Models\DeerCamera;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'deer.camera_control.url' => 'http://camera-user:camera-password@192.0.2.1',
        'inertia.ssr.enabled' => false,
    ]);
});

function cameraTestOperator(): User
{
    $operator = User::factory()->create();
    config(['deer.camera_control.operator_id' => $operator->id]);

    return $operator;
}

/** @param array<string, ResponseSequence> $endpoints */
function fakeCameraControlEndpoints(array $endpoints): void
{
    Http::preventStrayRequests();
    Http::fake(array_map(fn (ResponseSequence $responses): Closure => fn (Request $request) => $request->hasHeader('Authorization')
        ? $responses($request)
        : Http::response('', 401, ['WWW-Authenticate' => 'Digest realm="camera", nonce="fixed", algorithm=MD5, qop="auth"']),
        $endpoints,
    ));
}

it('shows the test page and accepts only supported commands from a verified operator', function (): void {
    $operator = cameraTestOperator();
    $camera = DeerCamera::factory()->create(['stream_key' => 'camera-01']);
    $page = route('deer.camera-test');
    $sound = route('deer.run-camera-test', ['action' => 'sound']);
    Http::preventStrayRequests();

    $this->get($page)->assertRedirect(route('login'));
    $this->postJson($sound)->assertUnauthorized();
    $this->actingAs(User::factory()->create())->get($page)->assertForbidden();
    $this->postJson($sound)->assertForbidden();

    $this->actingAs($operator)->withoutVite()->get($page)
        ->assertInertia(fn (AssertableInertia $props) => $props
            ->component('deer/CameraTest')->where('camera.id', $camera->id)->where('lightOn', false));
    $this->postJson(route('deer.run-camera-test', ['action' => 'reboot']))->assertNotFound();
    $this->get($sound)->assertMethodNotAllowed();
    $this->postJson($sound, ['sound' => 'custom', 'volume' => 101])
        ->assertUnprocessable()->assertJsonValidationErrors(['sound', 'volume']);
    $this->postJson(route('deer.run-camera-test', ['action' => 'light']))
        ->assertUnprocessable()->assertJsonValidationErrors(['enabled']);
});

it('refuses overlapping camera commands', function (): void {
    $this->actingAs(cameraTestOperator());
    Http::preventStrayRequests();
    $lock = Cache::lock('deer:camera-01:control', 30);
    $lock->get();

    try {
        $this->postJson(route('deer.run-camera-test', ['action' => 'light']), ['enabled' => true])
            ->assertConflict()->assertJsonPath('message', 'A camera test is already running.');
    } finally {
        $lock->release();
    }
});

it('starts with the light test off and restores all previous settings only when switched off', function (): void {
    $this->actingAs(cameraTestOperator())->withoutVite();
    DeerCamera::factory()->create(['stream_key' => 'camera-01']);
    $url = 'http://192.0.2.1/ISAPI/Image/channels/1/SupplementLight';
    $settings = '<SupplementLight xmlns="http://www.std-cgi.com/ver20/XMLSchema"><supplementLightMode>irLight</supplementLightMode><whiteLightBrightness>35</whiteLightBrightness></SupplementLight>';
    $accepted = '<ResponseStatus><statusCode>1</statusCode></ResponseStatus>';
    $run = route('deer.run-camera-test', ['action' => 'light']);
    fakeCameraControlEndpoints([$url => Http::sequence()->push($settings)->push($accepted)->push($accepted)]);

    $this->postJson($run, ['enabled' => false])->assertOk()->assertJsonPath('lightOn', false);
    Http::assertNothingSent();
    $this->postJson($run, ['enabled' => true])->assertOk()->assertJsonPath('lightOn', true);
    $this->postJson($run, ['enabled' => true])->assertOk()->assertJsonPath('lightOn', true);
    $this->get(route('deer.camera-test'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('lightOn', true));

    expect(Http::recorded(fn (Request $request): bool => $request->hasHeader('Authorization')))->toHaveCount(2);
    $this->postJson($run, ['enabled' => false])->assertOk()->assertJsonPath('lightOn', false);
    $this->postJson($run, ['enabled' => false])->assertOk()->assertJsonPath('lightOn', false);

    $requests = Http::recorded(fn (Request $request): bool => $request->hasHeader('Authorization'))->values()->map(fn (array $call): Request => $call[0]);
    expect($requests->map(fn (Request $request): string => $request->method())->all())->toBe(['GET', 'PUT', 'PUT']);
    expect($requests[1]->body())->toContain('<supplementLightMode>colorVuWhiteLight</supplementLightMode>', '<whiteLightBrightness>35</whiteLightBrightness>');
    expect($requests[2]->body())->toBe($settings);
});

it('preserves the previous lighting settings when switching off fails and retries on the next off request', function (): void {
    $this->actingAs(cameraTestOperator());
    $url = 'http://192.0.2.1/ISAPI/Image/channels/1/SupplementLight';
    $settings = '<SupplementLight><supplementLightMode>eventIntelligence</supplementLightMode></SupplementLight>';
    $accepted = '<ResponseStatus><statusCode>1</statusCode></ResponseStatus>';
    $run = route('deer.run-camera-test', ['action' => 'light']);
    Sleep::fake();
    fakeCameraControlEndpoints([$url => Http::sequence()->push($settings)->push($accepted)->pushStatus(500)->pushStatus(500)->push($accepted)]);

    $this->postJson($run, ['enabled' => true])->assertOk()->assertJsonPath('lightOn', true);
    $this->postJson($run, ['enabled' => false])->assertStatus(502)
        ->assertJsonPath('message', 'The camera did not confirm restoration of the previous light setting. Run this test again to retry.');
    $this->postJson($run, ['enabled' => false])->assertOk()->assertJsonPath('lightOn', false);

    $requests = Http::recorded(fn (Request $request): bool => $request->hasHeader('Authorization'))->values()->map(fn (array $call): Request => $call[0]);
    expect($requests[4]->body())->toBe($settings);
});

it('restores the original light mode if the camera rejects the on command', function (): void {
    $this->actingAs(cameraTestOperator())->withoutVite();
    DeerCamera::factory()->create(['stream_key' => 'camera-01']);
    $url = 'http://192.0.2.1/ISAPI/Image/channels/1/SupplementLight';
    $settings = '<SupplementLight><supplementLightMode>irLight</supplementLightMode></SupplementLight>';
    $accepted = '<ResponseStatus><statusCode>1</statusCode></ResponseStatus>';
    fakeCameraControlEndpoints([$url => Http::sequence()->push($settings)->pushStatus(500)->push($accepted)]);

    $this->postJson(route('deer.run-camera-test', ['action' => 'light']), ['enabled' => true])
        ->assertStatus(502)->assertJsonPath('message', 'The camera rejected the test light setting.');
    expect(Http::recorded(fn (Request $request): bool => $request->hasHeader('Authorization'))->last()[0]->body())->toBe($settings);
    $this->get(route('deer.camera-test'))->assertInertia(fn (AssertableInertia $page) => $page->where('lightOn', false));
});

it('allows switching off after reaching the rate limit', function (): void {
    $this->actingAs(cameraTestOperator());
    $url = 'http://192.0.2.1/ISAPI/Image/channels/1/SupplementLight';
    $settings = '<SupplementLight><supplementLightMode>irLight</supplementLightMode></SupplementLight>';
    $accepted = '<ResponseStatus><statusCode>1</statusCode></ResponseStatus>';
    $run = route('deer.run-camera-test', ['action' => 'light']);
    fakeCameraControlEndpoints([$url => Http::sequence()->push($settings)->push($accepted)->push($accepted)]);

    foreach (range(1, 6) as $attempt) {
        $this->postJson($run, ['enabled' => true])->assertOk();
    }
    $this->postJson($run, ['enabled' => true])->assertTooManyRequests();
    $this->postJson($run, ['enabled' => false])->assertOk()->assertJsonPath('lightOn', false);
});

it('plays the selected sound once at the requested volume and restores the previous volume', function (string $sound, int $id): void {
    $this->actingAs(cameraTestOperator());
    $base = 'http://192.0.2.1/ISAPI/Event/triggers/notifications/AudioAlarm';
    $speaker = 'http://192.0.2.1/ISAPI/System/TwoWayAudio/channels/1';
    $settings = '<TwoWayAudioChannel><speakerVolume>80</speakerVolume><microphoneVolume>40</microphoneVolume></TwoWayAudioChannel>';
    $accepted = '<ResponseStatus><statusCode>1</statusCode></ResponseStatus>';
    $test = $base.'/'.$id.'/test?format=json';
    $endpoints = [
        $speaker => Http::sequence()->push($settings)->push($accepted)->push($accepted),
        $test => Http::sequence()->push(['statusCode' => 1]),
    ];
    if ($sound === 'bark') {
        $endpoints[$base.'/customAudioInfo?format=json'] = Http::sequence()->push(['CustomAudioInfo' => ['CustomAudioList' => [
            ['customAudioID' => 1, 'customAudioName' => 'Plants test dog bark'],
        ]]]);
    }
    Sleep::fake();
    fakeCameraControlEndpoints($endpoints);

    $this->postJson(route('deer.run-camera-test', ['action' => 'sound']), ['sound' => $sound, 'volume' => 15])
        ->assertOk()->assertJsonPath('message', 'The camera accepted the sound command.');

    $requests = Http::recorded(fn (Request $request): bool => $request->hasHeader('Authorization'))->values()->map(fn (array $call): Request => $call[0]);
    expect($requests[1]->body())->toContain('<speakerVolume>15</speakerVolume>', '<microphoneVolume>40</microphoneVolume>');
    expect($requests->filter(fn (Request $request): bool => $request->url() === $test && $request->body() === '{}'))->toHaveCount(1);
    expect($requests->last()->body())->toBe($settings);
    Sleep::assertSequence([Sleep::for(2)->seconds()]);
})->with([['bark', 13], ['beep', 12]]);

it('does not play an unrelated clip when the dog bark slot has been replaced', function (): void {
    $this->actingAs(cameraTestOperator());
    fakeCameraControlEndpoints([
        'http://192.0.2.1/ISAPI/System/TwoWayAudio/channels/1' => Http::sequence()->push(
            '<TwoWayAudioChannel><speakerVolume>15</speakerVolume></TwoWayAudioChannel>',
        ),
        'http://192.0.2.1/ISAPI/Event/triggers/notifications/AudioAlarm/customAudioInfo?format=json' => Http::sequence()->push([
            'CustomAudioInfo' => ['CustomAudioList' => [['customAudioID' => 1, 'customAudioName' => 'Another sound']]],
        ]),
    ]);

    $this->postJson(route('deer.run-camera-test', ['action' => 'sound']), ['sound' => 'bark', 'volume' => 15])
        ->assertServiceUnavailable()->assertJsonPath('message', 'The dog bark clip is missing from the camera.');
});
