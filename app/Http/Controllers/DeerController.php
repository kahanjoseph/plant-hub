<?php

namespace App\Http\Controllers;

use App\Deer\Archive;
use App\Jobs\SaveDeerClip;
use App\Models\DeerCamera;
use App\Models\DeerSighting;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Inertia\Inertia;
use Inertia\Response;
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
            'archive' => $camera === null ? [] : $archive->ranges($camera, now()->toImmutable()->subHours(48)),
            'sightings' => $sightings?->through(fn (DeerSighting $sighting): array => $sighting->only([
                'id', 'started_at', 'ended_at', 'confidence', 'review_status', 'alert_status', 'clip_status',
            ])),
            'clipUsedBytes' => (int) DeerSighting::query()->sum('clip_bytes'),
            'clipBudgetBytes' => config()->integer('deer.clip_budget_bytes'),
        ]);
    }

    public function archive(Request $request, DeerCamera $camera, Archive $archive): StreamedResponse
    {
        $data = $request->validate([
            'start' => ['required', 'date', 'after_or_equal:'.now()->subHours(48)->toIso8601String(), 'before:now'],
            'duration' => ['sometimes', 'integer', 'min:1', 'max:300'],
        ]);

        try {
            $upstream = Http::connectTimeout(2)->timeout(60)->withOptions(['stream' => true, 'read_timeout' => 15])
                ->get($archive->url($camera, CarbonImmutable::parse($data['start'])->utc(), (int) ($data['duration'] ?? 120)));
        } catch (ConnectionException) {
            abort(503, 'The camera archive is temporarily unavailable.');
        }

        abort_if($upstream->notFound(), 404, 'There is no recording at that time.');
        abort_unless($upstream->successful(), 503, 'The camera archive is temporarily unavailable.');

        $stream = $upstream->toPsrResponse()->getBody();

        return response()->stream(function () use ($stream): void {
            try {
                while (! $stream->eof() && ! connection_aborted()) {
                    $chunk = $stream->read(64 * 1024);
                    if ($chunk === '') {
                        break;
                    }
                    echo $chunk;
                    flush();
                }
            } finally {
                $stream->close();
            }
        }, 200, ['Content-Type' => 'video/mp4', 'Cache-Control' => 'private, no-store']);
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
