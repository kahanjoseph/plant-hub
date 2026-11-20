<?php

namespace App\Http\Controllers;

use App\Deer\CameraControls;
use App\Deer\Deterrent;
use App\Models\DeerCamera;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;
use Inertia\Response;

class DeerCameraTestController extends Controller
{
    public function show(): Response
    {
        abort_unless(CameraControls::configured(), 503, 'Camera controls are unavailable.');

        $camera = DeerCamera::query()->where('stream_key', CameraControls::STREAM_KEY)->firstOrFail();

        return Inertia::render('deer/CameraTest', [
            'camera' => $camera->only('id', 'name'),
            'lightOn' => CameraControls::lightOn(),
            'deterrentArmed' => Deterrent::armedSession() !== null,
        ]);
    }

    public function store(Request $request, string $action, CameraControls $camera): JsonResponse
    {
        abort_unless(CameraControls::configured(), 503, 'Camera controls are unavailable.');

        $data = $request->validate($action === 'sound'
            ? [
                'sound' => ['required', 'in:bark,beep'],
                'volume' => ['required', 'integer', 'between:1,100'],
            ]
            : ['enabled' => ['required', 'boolean']]);

        $enabled = (bool) ($data['enabled'] ?? false);
        if ($action === 'deterrent') {
            Deterrent::setArmed($enabled);

            return $this->result($enabled ? 'Automatic deer deterrent armed.' : 'Automatic deer deterrent disarmed.');
        }

        if ($action === 'sound' || $enabled) {
            $allowed = RateLimiter::attempt('deer:camera-test:'.$request->user()->getAuthIdentifier(), 6, fn (): bool => true);
            abort_unless($allowed, 429, 'Too many camera tests. Wait a minute and try again.');
        }

        $lock = Cache::lock(CameraControls::CONTROL_LOCK, 30);
        abort_unless($lock->get(), 409, 'A camera test is already running.');

        try {
            $camera->restoreDeterrentSettings();
            if ($action === 'light') {
                $camera->setLight($enabled);
                $message = $enabled ? 'White-light test is on.' : 'White-light test is off.';
            } else {
                $message = $camera->playSound($data['sound'], (int) $data['volume']);
            }

            return $this->result($message);
        } catch (ConnectionException) {
            abort(503, 'Could not reach the camera.');
        } finally {
            $lock->release();
        }
    }

    private function result(string $message): JsonResponse
    {
        return response()->json([
            'message' => $message,
            'lightOn' => CameraControls::lightOn(),
            'deterrentArmed' => Deterrent::armedSession() !== null,
        ]);
    }
}
