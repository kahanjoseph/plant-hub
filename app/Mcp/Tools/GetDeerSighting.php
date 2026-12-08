<?php

namespace App\Mcp\Tools;

use App\Deer\TrainingFrames;
use App\Mcp\Tools\Concerns\PresentsSightings;
use App\Models\DeerSighting;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Show one deer sighting: its details, its saved clip and the training photos the detector kept while it lasted.')]
class GetDeerSighting extends Tool
{
    use PresentsSightings;

    public function handle(Request $request, TrainingFrames $trainingFrames): Response|ResponseFactory
    {
        $data = $request->validate(['id' => ['required', 'integer']]);
        $sighting = DeerSighting::query()->with('camera')->whereKey($data['id'])->first();
        if ($sighting === null) {
            return Response::error("There is no deer sighting {$data['id']}.");
        }

        $frames = $sighting->camera === null ? [] : $trainingFrames->between(
            $sighting->started_at,
            $sighting->ended_at ?? now()->toImmutable(),
            $sighting->camera->stream_key,
        );
        $labels = $trainingFrames->labelsFor($frames);

        return Response::structured([
            ...$this->presentSighting($sighting),
            'clip' => [
                'status' => $sighting->clip_status,
                'bytes' => $sighting->clip_bytes,
                'url' => $sighting->clip_status === 'ready' ? route('deer.clip', $sighting) : null,
            ],
            'training_frames' => array_map(
                fn (array $frame): array => $trainingFrames->present($frame, $labels[$frame['file']] ?? null),
                $frames,
            ),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('The sighting id.')->required(),
        ];
    }
}
