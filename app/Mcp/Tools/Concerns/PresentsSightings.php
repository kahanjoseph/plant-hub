<?php

namespace App\Mcp\Tools\Concerns;

use App\Models\DeerSighting;

trait PresentsSightings
{
    /**
     * @return array{id: int, kind: string, camera: string|null, started_at: string, ended_at: string|null, duration_seconds: int|null, confidence: float|null, trigger_rule: string|null, review_status: string, alert_status: string, clip_status: string}
     */
    protected function presentSighting(DeerSighting $sighting): array
    {
        return [
            'id' => $sighting->id,
            'kind' => $sighting->kind,
            'camera' => $sighting->camera?->name,
            'started_at' => $sighting->started_at->toIso8601String(),
            'ended_at' => $sighting->ended_at?->toIso8601String(),
            'duration_seconds' => $sighting->ended_at === null ? null : (int) $sighting->started_at->diffInSeconds($sighting->ended_at),
            'confidence' => $sighting->confidence,
            'trigger_rule' => $sighting->trigger_rule,
            'review_status' => $sighting->review_status,
            'alert_status' => $sighting->alert_status,
            'clip_status' => $sighting->clip_status,
        ];
    }
}
