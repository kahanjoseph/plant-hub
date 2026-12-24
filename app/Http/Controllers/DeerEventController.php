<?php

namespace App\Http\Controllers;

use App\Deer\CameraControls;
use App\Deer\Deterrent;
use App\Deer\Fence;
use App\Jobs\RunDeerDeterrent;
use App\Jobs\SaveDeerClip;
use App\Jobs\SendDeerAlert;
use App\Jobs\SwitchDeerFence;
use App\Models\DeerCamera;
use App\Models\DeerSighting;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DeerEventController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $token = config('deer.ingest_token');

        abort_unless(
            in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)
            && is_string($token) && $token !== ''
            && hash_equals($token, $request->bearerToken() ?? ''),
            403,
        );

        $data = $request->validate([
            'camera' => ['required', 'string', 'max:100'],
            'event_id' => ['required', 'uuid'],
            'type' => ['required', 'in:start,end,person'],
            'observed_at' => ['required', 'date'],
            'kind' => ['exclude_unless:type,start', 'sometimes', Rule::in(DeerSighting::KINDS)],
            'confidence' => ['required_if:type,start', 'nullable', 'numeric', 'between:0,1'],
            'trigger_rule' => ['exclude_unless:type,start', 'nullable', 'string', 'in:two_at_65,two_at_75,one_at_85_one_at_65,one_at_90'],
            'frames' => ['exclude_unless:type,start', 'sometimes', 'array', 'list', 'max:5'],
            'frames.*.observed_at' => ['required', 'date'],
            'frames.*.deer_confidence' => ['required', 'numeric', 'between:0,1'],
            'frames.*.classifications' => ['present', 'array', 'list', 'max:10'],
            'frames.*.classifications.*.label' => ['required', 'string', 'max:255'],
            'frames.*.classifications.*.score' => ['required', 'numeric', 'between:0,1'],
        ]);

        if ($data['type'] === 'person') {
            DeerCamera::query()->where('stream_key', $data['camera'])->firstOrFail();
            Fence::recordHuman(CarbonImmutable::parse($data['observed_at'])->utc());
            if (Fence::configured()) {
                SwitchDeerFence::turnOff();
            }

            return response()->noContent();
        }

        DB::transaction(function () use ($data): void {
            $camera = DeerCamera::query()->where('stream_key', $data['camera'])->lockForUpdate()->firstOrFail();
            $sighting = $camera->sightings()->where('event_id', $data['event_id'])->first();
            $observedAt = CarbonImmutable::parse($data['observed_at'])->utc();

            if ($data['type'] === 'start') {
                $kind = $data['kind'] ?? 'deer';
                $turnedOutToBe = $sighting?->kind === 'animal' && $kind !== 'animal' && $sighting->ended_at === null;
                if ($sighting !== null && ! $turnedOutToBe) {
                    return;
                }

                $shouldAlert = $kind === 'deer'
                    && config()->boolean('deer.telegram.enabled')
                    && $observedAt->between(now()->subSeconds(10), now()->addSeconds(2));
                $sighting ??= $camera->sightings()->make([
                    'event_id' => $data['event_id'],
                    'started_at' => $observedAt,
                    'review_status' => 'unreviewed',
                    'clip_status' => 'waiting',
                ]);
                $sighting->fill([
                    'kind' => $kind,
                    'confidence' => $data['confidence'],
                    'trigger_rule' => $data['trigger_rule'] ?? null,
                    'alert_status' => $shouldAlert ? 'pending' : 'skipped',
                ])->save();
                $sighting->frames()->delete();
                foreach ($data['frames'] ?? [] as $index => $frame) {
                    $sighting->frames()->create([
                        'position' => $index + 1,
                        'observed_at' => CarbonImmutable::parse($frame['observed_at'])->utc(),
                        'deer_confidence' => $frame['deer_confidence'],
                        'guesses' => $frame['classifications'],
                    ]);
                }

                if ($shouldAlert) {
                    Bus::dispatch((new SendDeerAlert($sighting->id))->onConnection('database')->onQueue('deer-alerts')->beforeCommit());
                }

                if ($kind !== 'deer') {
                    return;
                }

                $armed = Deterrent::armedSession();
                if ($armed !== null && $camera->stream_key === CameraControls::STREAM_KEY && CameraControls::configured() && Deterrent::isFresh($observedAt)) {
                    RunDeerDeterrent::enqueue($sighting, $armed);
                }

                if ($camera->stream_key === CameraControls::STREAM_KEY && Fence::mayRun() && Deterrent::isFresh($observedAt)) {
                    SwitchDeerFence::turnOnFor($sighting);
                }

                return;
            }

            abort_if($sighting === null, 409, 'Sighting start has not arrived.');
            if ($sighting->ended_at === null) {
                abort_if($observedAt->lt($sighting->started_at), 422, 'Sighting end precedes its start.');
                $sighting->update(['ended_at' => $observedAt, 'clip_status' => 'pending']);
                SaveDeerClip::enqueue($sighting);
                if ($sighting->kind === 'deer' && Fence::configured() && $camera->stream_key === CameraControls::STREAM_KEY) {
                    SwitchDeerFence::turnOff();
                }
            }
        }, attempts: 3);

        return response()->noContent();
    }
}
