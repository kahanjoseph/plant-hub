<?php

namespace App\Jobs;

use App\Models\DeerSighting;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class SendDeerAlert implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $sightingId) {}

    public function handle(): void
    {
        $sighting = DeerSighting::query()->with('camera')->findOrFail($this->sightingId);
        $token = config('deer.telegram.token');
        $chat = config('deer.telegram.chat_id');

        $canSend = $sighting->ended_at === null && $sighting->triggeredAt()->gte(now()->subSeconds(10))
            && config()->boolean('deer.telegram.enabled') && is_string($token) && $token !== ''
            && filled($chat);

        $claimed = DeerSighting::query()->whereKey($sighting->id)->where('alert_status', 'pending')
            ->update(['alert_status' => $canSend ? 'unknown' : 'skipped']);

        if (! $claimed || ! $canSend) {
            return;
        }

        try {
            $result = Http::connectTimeout(2)->timeout(4)
                ->post('https://api.telegram.org/bot'.$token.'/sendMessage', [
                    'chat_id' => $chat,
                    'text' => 'Deer sighting · '.$sighting->camera->name.' · '
                        .$sighting->triggeredAt()->setTimezone('America/New_York')->format('M j, g:i:s A T')
                        .' · Sighting #'.$sighting->id,
                ]);
        } catch (ConnectionException) {
            return;
        }

        if ($result->successful() && $result->json('ok') === true) {
            $sighting->update(['alert_status' => 'sent']);
        } elseif ($result->clientError()) {
            $sighting->update(['alert_status' => 'failed']);
        }
    }
}
