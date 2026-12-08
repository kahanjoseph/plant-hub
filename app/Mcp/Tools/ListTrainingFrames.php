<?php

namespace App\Mcp\Tools;

use App\Deer\TrainingFrames;
use App\Models\DeerTrainingFrameLabel;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('List the photos the detector kept for model training, newest first, without the images. Use view-training-frames to look at them.')]
class ListTrainingFrames extends Tool
{
    public function handle(Request $request, TrainingFrames $trainingFrames): ResponseFactory
    {
        $data = $request->validate([
            'camera' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'detector_kind' => ['nullable', Rule::in(TrainingFrames::KINDS)],
            'review' => ['nullable', 'in:unlabeled,labeled,any'],
            'label' => ['nullable', Rule::in(DeerTrainingFrameLabel::LABELS)],
            'max_deer_score' => ['nullable', 'numeric', 'between:0,1'],
            'limit' => ['nullable', 'integer', 'between:1,100'],
            'offset' => ['nullable', 'integer', 'min:0'],
        ]);
        $to = isset($data['to']) ? CarbonImmutable::parse($data['to']) : now()->toImmutable();
        $from = isset($data['from']) ? CarbonImmutable::parse($data['from']) : $to->subDays(7);
        $review = isset($data['label']) ? 'labeled' : ($data['review'] ?? 'any');
        $limit = (int) ($data['limit'] ?? 30);
        $offset = (int) ($data['offset'] ?? 0);

        $frames = $trainingFrames->between($from, $to, $data['camera'] ?? null);
        $labels = $trainingFrames->labelsFor($frames);
        $matching = array_values(array_filter($frames, function (array $frame) use ($data, $labels, $review): bool {
            $label = $labels[$frame['file']] ?? null;

            return (! isset($data['detector_kind']) || $frame['kind'] === $data['detector_kind'])
                && (! isset($data['max_deer_score']) || $frame['deer_score'] <= (float) $data['max_deer_score'])
                && match ($review) {
                    'unlabeled' => $label === null,
                    'labeled' => $label !== null,
                    default => true,
                }
            && (! isset($data['label']) || $label?->label === $data['label']);
        }));

        return Response::structured([
            'total' => count($matching),
            'offset' => $offset,
            'frames' => array_map(
                fn (array $frame): array => $trainingFrames->present($frame, $labels[$frame['file']] ?? null),
                array_slice($matching, $offset, $limit),
            ),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'camera' => $schema->string()->description('Camera stream key, such as camera-01. Defaults to all cameras.'),
            'from' => $schema->string()->description('ISO 8601 start. Defaults to 7 days before "to".'),
            'to' => $schema->string()->description('ISO 8601 end. Defaults to now.'),
            'detector_kind' => $schema->string()->enum(TrainingFrames::KINDS)->description('What SpeciesNet thought the photo showed.'),
            'review' => $schema->string()->enum(['unlabeled', 'labeled', 'any'])->default('any'),
            'label' => $schema->string()->enum(DeerTrainingFrameLabel::LABELS)->description('Only photos given this label.'),
            'max_deer_score' => $schema->number()->description('Only photos whose best deer score is at most this, 0 to 1. Low scores are the uncertain ones.'),
            'limit' => $schema->integer()->min(1)->max(100)->default(30),
            'offset' => $schema->integer()->min(0)->default(0),
        ];
    }
}
