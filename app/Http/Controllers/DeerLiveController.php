<?php

namespace App\Http\Controllers;

use App\Models\DeerCamera;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class DeerLiveController extends Controller
{
    public function __invoke(Request $request, DeerCamera $camera, string $asset): Response
    {
        $path = '/'.rawurlencode($camera->stream_key).'/'.($asset === 'player' ? '' : $asset);
        $session = $request->query('session');
        $query = match (true) {
            $asset === 'index.m3u8' => ['cookieCheck' => '1'],
            is_string($session) && Str::isUuid($session) => ['session' => $session],
            default => [],
        };

        try {
            $upstream = Http::connectTimeout(1)->timeout(12)->withoutRedirecting()
                ->get(rtrim(config()->string('deer.live_url'), '/').$path, $query);
        } catch (ConnectionException) {
            abort(503, 'The live camera feed is temporarily unavailable.');
        }

        abort_if($upstream->notFound(), 404);
        abort_unless($upstream->successful(), 503, 'The live camera feed is temporarily unavailable.');

        $type = match (pathinfo($asset, PATHINFO_EXTENSION)) {
            '' => 'text/html; charset=UTF-8',
            'js' => 'application/javascript',
            'm3u8' => 'application/vnd.apple.mpegurl',
            'ts' => 'video/mp2t',
            default => 'video/mp4',
        };

        return response($upstream->body(), 200, [
            'Content-Type' => $type,
            'Cache-Control' => 'private, no-store',
            'X-Frame-Options' => 'SAMEORIGIN',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
