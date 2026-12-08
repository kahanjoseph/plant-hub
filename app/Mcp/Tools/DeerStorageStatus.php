<?php

namespace App\Mcp\Tools;

use App\Deer\TrainingFrames;
use App\Models\DeerSighting;
use App\Models\DeerTrainingFrameLabel;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Show disk space used by saved sighting clips against their budget, and by the detector\'s training photos.')]
class DeerStorageStatus extends Tool
{
    public function handle(Request $request, TrainingFrames $trainingFrames): ResponseFactory
    {
        $trainingDisk = $trainingFrames->diskUsage();

        return Response::structured([
            'clips' => [
                'ready' => DeerSighting::query()->where('clip_status', 'ready')->count(),
                'used_bytes' => (int) DeerSighting::query()->sum('clip_bytes'),
                'budget_bytes' => config()->integer('deer.clip_budget_bytes'),
            ],
            'training_frames' => [
                'photos_on_disk' => $trainingDisk['files'],
                'used_bytes' => $trainingDisk['bytes'],
                'labels_saved' => DeerTrainingFrameLabel::query()->count(),
            ],
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
