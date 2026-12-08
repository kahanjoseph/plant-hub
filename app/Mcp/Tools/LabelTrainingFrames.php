<?php

namespace App\Mcp\Tools;

use App\Deer\TrainingFrames;
use App\Models\DeerTrainingFrameLabel;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[IsIdempotent]
#[Description('Save what training photos really show, replacing any earlier label. Labels are kept after the detector prunes the photos.')]
class LabelTrainingFrames extends Tool
{
    public function handle(Request $request, TrainingFrames $trainingFrames): ResponseFactory
    {
        $data = $request->validate([
            'labels' => ['required', 'array', 'between:1,50'],
            'labels.*.file' => ['required', 'string', 'distinct', 'max:200'],
            'labels.*.label' => ['required', Rule::in(DeerTrainingFrameLabel::LABELS)],
            'labels.*.deer_count' => ['nullable', 'integer', 'between:1,20', 'prohibited_unless:labels.*.label,deer'],
            'labels.*.notes' => ['nullable', 'string', 'max:500'],
        ]);

        $saved = [];
        $missing = [];
        DB::transaction(function () use ($data, $trainingFrames, &$saved, &$missing): void {
            foreach ($data['labels'] as $entry) {
                $label = DeerTrainingFrameLabel::query()->where('file', $entry['file'])->first();
                if ($label === null) {
                    $frame = $trainingFrames->find($entry['file']);
                    if ($frame === null) {
                        $missing[] = $entry['file'];

                        continue;
                    }

                    $label = new DeerTrainingFrameLabel([
                        'file' => $frame['file'],
                        'camera' => $frame['camera'],
                        'observed_at' => $frame['observed_at'],
                        'detector_kind' => $frame['kind'],
                    ]);
                }
                $label->fill([
                    'label' => $entry['label'],
                    'deer_count' => $entry['deer_count'] ?? null,
                    'notes' => $entry['notes'] ?? null,
                ])->save();
                $saved[] = $entry['file'];
            }
        });

        return Response::structured(['saved' => $saved, 'not_found' => $missing]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'labels' => $schema->array()->min(1)->max(50)->required()->items($schema->object([
                'file' => $schema->string()->description('File name from list-training-frames.')->required(),
                'label' => $schema->string()->enum(DeerTrainingFrameLabel::LABELS)->required()
                    ->description('deer: at least one deer is visible. other-animal: an animal, but no deer. empty: no animal. unusable: too dark, blurred or obstructed to tell.'),
                'deer_count' => $schema->integer()->min(1)->max(20)->description('How many deer are visible. Only with label "deer".'),
                'notes' => $schema->string()->max(500)->description('Anything worth knowing, such as "fawn, half hidden by the hedge".'),
            ])),
        ];
    }
}
