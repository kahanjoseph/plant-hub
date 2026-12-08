<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\PresentsSightings;
use App\Models\DeerCamera;
use App\Models\DeerSighting;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Record a deer the detector missed, within the last 48 hours, and save its clip from the camera archive. No alert is sent.')]
class RecordMissedSighting extends Tool
{
    use PresentsSightings;

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'camera_id' => ['nullable', 'integer', 'exists:deer_cameras,id'],
            'started_at' => ['required', 'date', 'after_or_equal:'.now()->subHours(48)->toIso8601String(), 'before:now'],
            'ended_at' => ['required', 'date', 'after:started_at', 'before_or_equal:now'],
        ]);
        $cameraId = $data['camera_id'] ?? DeerCamera::query()->orderBy('id')->value('id');
        if ($cameraId === null) {
            return Response::error('There is no deer camera to record against.');
        }

        $sighting = DeerSighting::recordMissed(
            (int) $cameraId,
            CarbonImmutable::parse($data['started_at']),
            CarbonImmutable::parse($data['ended_at']),
        );

        return Response::structured($this->presentSighting($sighting->load('camera')));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'camera_id' => $schema->integer()->description('Defaults to the first camera.'),
            'started_at' => $schema->string()->description('ISO 8601 time the deer appeared, within the last 48 hours.')->required(),
            'ended_at' => $schema->string()->description('ISO 8601 time the deer left.')->required(),
        ];
    }
}
