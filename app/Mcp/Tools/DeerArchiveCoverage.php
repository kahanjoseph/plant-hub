<?php

namespace App\Mcp\Tools;

use App\Deer\Archive;
use App\Models\DeerCamera;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Show which stretches of the last 48 hours the camera archive has recorded, and the gaps between them.')]
class DeerArchiveCoverage extends Tool
{
    private const GAP_SECONDS = 5;

    public function handle(Request $request, Archive $archive): Response|ResponseFactory
    {
        $data = $request->validate([
            'camera_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $camera = isset($data['camera_id'])
            ? DeerCamera::query()->whereKey($data['camera_id'])->first()
            : DeerCamera::query()->orderBy('id')->first();
        if ($camera === null) {
            return Response::error('There is no such deer camera.');
        }

        $from = isset($data['from']) ? CarbonImmutable::parse($data['from'])->utc() : now()->toImmutable()->subHours(48);
        $to = isset($data['to']) ? CarbonImmutable::parse($data['to'])->utc() : now()->toImmutable();
        $ranges = $archive->ranges($camera, $from, $to);
        if ($ranges === null) {
            return Response::error('The camera archive is not reachable right now.');
        }

        $gaps = [];
        $recordedSeconds = 0.0;
        $previousEnd = null;
        foreach ($ranges as $range) {
            $start = CarbonImmutable::parse($range['start']);
            $end = CarbonImmutable::parse($range['end']);
            $recordedSeconds += $start->diffInSeconds($end);
            if ($previousEnd !== null && $previousEnd->diffInSeconds($start) > self::GAP_SECONDS) {
                $gaps[] = ['start' => $previousEnd->toIso8601String(), 'end' => $start->toIso8601String()];
            }
            $previousEnd = $previousEnd === null ? $end : $previousEnd->max($end);
        }

        return Response::structured([
            'camera' => $camera->name,
            'from' => $from->toIso8601String(),
            'to' => $to->toIso8601String(),
            'recorded_seconds' => (int) round($recordedSeconds),
            'ranges' => $ranges,
            'gaps' => $gaps,
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'camera_id' => $schema->integer()->description('Defaults to the first camera.'),
            'from' => $schema->string()->description('ISO 8601 start. Defaults to 48 hours ago, the archive\'s limit.'),
            'to' => $schema->string()->description('ISO 8601 end. Defaults to now.'),
        ];
    }
}
