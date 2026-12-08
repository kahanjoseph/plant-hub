<?php

namespace App\Mcp\Tools;

use App\Deer\TrainingFrames;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Look at up to 6 training photos (960x540 JPEG), each preceded by its details and any saved label.')]
class ViewTrainingFrames extends Tool
{
    public function handle(Request $request, TrainingFrames $trainingFrames): ResponseFactory
    {
        $data = $request->validate([
            'files' => ['required', 'array', 'between:1,6'],
            'files.*' => ['required', 'string', 'distinct', 'max:200'],
        ]);

        $frames = [];
        $responses = [];
        foreach ($data['files'] as $file) {
            $frame = $trainingFrames->find($file);
            if ($frame === null) {
                $responses[] = Response::text("{$file}: not found. It may have been pruned.");

                continue;
            }
            $frames[] = $frame;
        }

        $labels = $trainingFrames->labelsFor($frames);
        foreach ($frames as $frame) {
            $responses[] = Response::json($trainingFrames->present($frame, $labels[$frame['file']] ?? null));
            $responses[] = Response::image((string) file_get_contents($frame['path']), 'image/jpeg');
        }

        return Response::make($responses);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'files' => $schema->array()->items($schema->string())->min(1)->max(6)
                ->description('File names from list-training-frames.')->required(),
        ];
    }
}
