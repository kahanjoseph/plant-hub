<?php

namespace App\Http\Controllers;

use App\Deer\Archive;
use App\Deer\CameraControls;
use App\Jobs\RunDeerModel;
use App\Models\DeerCamera;
use App\Models\DeerModelRun;
use App\Models\DeerSighting;
use App\Models\DeerSightingFrame;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Psr\Http\Message\StreamInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DeerController extends Controller
{
    public function index(Request $request, Archive $archive): Response
    {
        $kind = $request->validate(['kind' => ['nullable', Rule::in(DeerSighting::KINDS)]])['kind'] ?? null;
        $camera = DeerCamera::query()->orderBy('id')->first();
        $sightings = $camera?->sightings()->with(['frames', 'modelRuns'])
            ->when($kind, fn (Builder $query, string $kind): Builder => $query->where('kind', $kind))
            ->latest('started_at')->simplePaginate(20)->withQueryString();

        return Inertia::render('deer/Index', [
            'camera' => $camera?->only('id', 'name'),
            'canTestCamera' => CameraControls::configured() && Gate::allows('control-deer-camera'),
            'archive' => $camera === null ? [] : $archive->ranges($camera, now()->toImmutable()->subHours(48)),
            'kind' => $kind,
            'models' => array_map(fn (array $model): string => $model['name'], config()->array('deer.models')),
            'sightings' => $sightings?->through(fn (DeerSighting $sighting): array => [
                ...$sighting->only([
                    'id', 'kind', 'started_at', 'ended_at', 'confidence', 'trigger_rule', 'review_status', 'alert_status', 'clip_status',
                ]),
                'frames' => $sighting->frames->map(fn (DeerSightingFrame $frame): array => [
                    ...$frame->only('position', 'observed_at', 'deer_confidence', 'guesses'),
                    'has_image' => is_file($frame->setRelation('sighting', $sighting)->imagePath()),
                ]),
                'model_runs' => $sighting->modelRuns->map(fn (DeerModelRun $run): array => $run->only(
                    'model', 'status', 'fps', 'first_deer_at', 'deer_confidence', 'first_person_at', 'person_confidence',
                )),
            ]),
            'clipUsedBytes' => (int) DeerSighting::query()->sum('clip_bytes'),
            'clipBudgetBytes' => config()->integer('deer.clip_budget_bytes'),
        ]);
    }

    public function foobar(Archive $archive): Response
    {
        $camera = DeerCamera::query()->orderBy('id')->first();
        $sightings = $camera?->sightings()->where('kind', 'deer')->latest('started_at')->simplePaginate(20);

        return Inertia::render('deer/Foobar', [
            'camera' => $camera?->only('id', 'name'),
            'canTestCamera' => CameraControls::configured() && Gate::allows('control-deer-camera'),
            'archive' => $camera === null ? [] : $archive->ranges($camera, now()->toImmutable()->subHours(48)),
            'sightings' => $sightings?->through(fn (DeerSighting $sighting): array => $sighting->only([
                'id',
                'started_at',
                'ended_at',
                'confidence',
                'trigger_rule',
                'review_status',
                'alert_status',
                'clip_status',
            ])),
            'clipUsedBytes' => (int) DeerSighting::query()->sum('clip_bytes'),
            'clipBudgetBytes' => config()->integer('deer.clip_budget_bytes'),
        ]);
    }

    public function archive(Request $request, DeerCamera $camera, Archive $archive): StreamedResponse
    {
        $data = $request->validate([
            'start' => ['required', 'date', 'after_or_equal:'.now()->subHours(48)->toIso8601String(), 'before:now'],
            'scan' => ['sometimes', 'boolean'],
            'duration' => ['sometimes', 'numeric', 'min:0.001', 'max:'.($request->boolean('scan') ? 90 : 300)],
        ]);
        $start = CarbonImmutable::parse($data['start'])->utc();
        if ($request->boolean('scan')) {
            return $this->scan($archive->url($camera, $start, (float) ($data['duration'] ?? 60)));
        }

        try {
            $upstream = Http::connectTimeout(2)->timeout(30)->get($archive->url(
                $camera,
                $start,
                (float) ($data['duration'] ?? 120),
                format: 'mp4',
            ));
        } catch (ConnectionException) {
            abort(503, 'The camera archive is temporarily unavailable.');
        }

        abort_if($upstream->notFound(), 404, 'There is no recording at that time.');
        abort_unless($upstream->successful(), 503, 'The camera archive is temporarily unavailable.');

        return $this->sendArchive($upstream->toPsrResponse()->getBody());
    }

    private function scan(string $source): StreamedResponse
    {
        $output = tmpfile();
        abort_if($output === false, 503, 'Could not prepare scan footage.');

        $stream = Utils::streamFor($output);
        try {
            $result = Process::timeout(15)->run([
                config()->string('deer.ffmpeg'), '-nostdin', '-loglevel', 'error', '-y',
                '-threads', '1', '-i', $source, '-map', '0:v:0', '-an', '-c:v', 'copy', '-copytb', '1',
                '-bsf:v', 'noise=drop=not(key),setts=pts=PTS/4:dts=DTS/4:duration=2.5/TB/4',
                '-abort_on', 'empty_output', '-f', 'mp4', $stream->getMetadata('uri'),
            ]);
        } catch (ProcessTimedOutException) {
            abort(503, 'The camera scan took too long to prepare.');
        }
        abort_unless($result->successful(), 503, 'Could not prepare scan footage.');

        return $this->sendArchive($stream);
    }

    private function sendArchive(StreamInterface $stream): StreamedResponse
    {
        $size = $stream->getSize();
        abort_unless($size > 0, 503, 'The camera archive returned an empty recording.');

        return response()->stream(function () use ($stream): void {
            try {
                while (! $stream->eof() && ! connection_aborted()) {
                    echo $stream->read(64 * 1024);
                    flush();
                }
            } finally {
                $stream->close();
            }
        }, 200, [
            'Content-Type' => 'video/mp4',
            'Content-Length' => (string) $size,
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'camera_id' => ['required', 'integer', 'exists:deer_cameras,id'],
            'started_at' => ['required', 'date', 'after_or_equal:'.now()->subHours(48)->toIso8601String(), 'before:now'],
            'ended_at' => ['required', 'date', 'after:started_at', 'before_or_equal:now'],
        ]);

        DeerSighting::recordMissed(
            (int) $data['camera_id'],
            CarbonImmutable::parse($data['started_at']),
            CarbonImmutable::parse($data['ended_at']),
        );

        return back();
    }

    public function review(Request $request, DeerSighting $sighting): RedirectResponse
    {
        $data = $request->validate([
            'review_status' => ['required', 'in:confirmed,false-positive'],
            'kind' => ['sometimes', Rule::in(DeerSighting::KINDS)],
        ]);
        if ($sighting->review_status === 'manual') {
            abort_unless(isset($data['kind']), 422, 'Only the type of a sighting entered by hand can change.');
            unset($data['review_status']);
        }
        $sighting->update($data);

        return back();
    }

    public function runModel(Request $request, DeerSighting $sighting): RedirectResponse
    {
        $data = $request->validate(['model' => ['required', 'string', Rule::in(array_keys(config()->array('deer.models')))]]);
        abort_unless($sighting->clip_status === 'ready', 409, 'This sighting has no saved clip.');

        $run = $sighting->modelRuns()->firstOrNew(['model' => $data['model']]);
        if (! in_array($run->status, ['pending', 'running'], true)) {
            $run->fill(['status' => 'pending'])->save();
            RunDeerModel::dispatch($run->id);
        }

        return back();
    }

    public function frame(DeerSighting $sighting, DeerSightingFrame $frame): BinaryFileResponse
    {
        abort_unless(is_file($frame->imagePath()), 404);

        return response()->file($frame->imagePath(), ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=86400']);
    }

    public function clip(DeerSighting $sighting): BinaryFileResponse
    {
        abort_unless($sighting->clip_status === 'ready' && is_file($sighting->clipPath()), 404);

        return response()->file($sighting->clipPath(), ['Content-Type' => 'video/mp4', 'Cache-Control' => 'private, no-store']);
    }

    public function deleteClip(DeerSighting $sighting): RedirectResponse
    {
        $sighting->deleteClip();

        return back();
    }
}
