<?php

namespace App\Http\Controllers;

use App\Deer\Archive;
use App\Deer\CameraControls;
use App\Jobs\SaveDeerClip;
use App\Models\DeerCamera;
use App\Models\DeerSighting;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Inertia\Inertia;
use Inertia\Response;
use Psr\Http\Message\StreamInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DeerController extends Controller
{
    public function index(Archive $archive): Response
    {
        $camera = DeerCamera::query()->orderBy('id')->first();
        $sightings = $camera?->sightings()->latest('started_at')->simplePaginate(20);

        return Inertia::render('deer/Index', [
            'camera' => $camera?->only('id', 'name'),
            'canTestCamera' => CameraControls::configured() && Gate::allows('control-deer-camera'),
            'archive' => $camera === null ? [] : $archive->ranges($camera, now()->toImmutable()->subHours(48)),
            'sightings' => $sightings?->through(fn (DeerSighting $sighting): array => $sighting->only([
                'id', 'started_at', 'ended_at', 'confidence', 'trigger_rule', 'review_status', 'alert_status', 'clip_status',
            ])),
            'clipUsedBytes' => (int) DeerSighting::query()->sum('clip_bytes'),
            'clipBudgetBytes' => config()->integer('deer.clip_budget_bytes'),
        ]);
    }

    public function foobar(Archive $archive): Response
    {
        $camera = DeerCamera::query()->orderBy('id')->first();
        $sightings = $camera?->sightings()->latest('started_at')->simplePaginate(20);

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

        DB::transaction(function () use ($data): void {
            $sighting = DeerSighting::query()->create([
                'deer_camera_id' => $data['camera_id'],
                'started_at' => CarbonImmutable::parse($data['started_at'])->utc(),
                'ended_at' => CarbonImmutable::parse($data['ended_at'])->utc(),
                'review_status' => 'manual',
                'alert_status' => 'skipped',
                'clip_status' => 'pending',
            ]);

            SaveDeerClip::enqueue($sighting);
        });

        return back();
    }

    public function review(Request $request, DeerSighting $sighting): RedirectResponse
    {
        $data = $request->validate(['review_status' => ['required', 'in:confirmed,false-positive']]);
        abort_if($sighting->review_status === 'manual', 422, 'This sighting was entered manually.');
        $sighting->update($data);

        return back();
    }

    public function clip(DeerSighting $sighting): BinaryFileResponse
    {
        abort_unless($sighting->clip_status === 'ready' && is_file($sighting->clipPath()), 404);

        return response()->file($sighting->clipPath(), ['Content-Type' => 'video/mp4', 'Cache-Control' => 'private, no-store']);
    }

    public function deleteClip(DeerSighting $sighting): RedirectResponse
    {
        DB::transaction(function () use ($sighting): void {
            $current = DeerSighting::query()->lockForUpdate()->findOrFail($sighting->id);
            if ($current->clip_status !== 'ready') {
                return;
            }

            $path = $current->clipPath();
            abort_if(is_file($path) && ! File::delete($path), 503, 'The saved clip could not be removed.');
            $current->update(['clip_status' => 'deleted', 'clip_bytes' => null]);
        });

        return back();
    }
}
