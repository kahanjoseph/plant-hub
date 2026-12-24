<?php

namespace App\Mcp\Tools;

use App\Deer\TrainingFrames;
use App\Models\DeerTrainingFrameLabel;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Collection;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Summarize training photos per day (UTC): how many of each kind the detector kept and how many still need a label, plus how often the detector\'s kind agreed with saved labels.')]
class TrainingFramesSummary extends Tool
{
    public function handle(Request $request, TrainingFrames $trainingFrames): ResponseFactory
    {
        $data = $request->validate([
            'camera' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $to = isset($data['to']) ? CarbonImmutable::parse($data['to']) : now()->toImmutable();
        $from = isset($data['from']) ? CarbonImmutable::parse($data['from']) : $to->subDays(30);

        $frames = $trainingFrames->between($from, $to, $data['camera'] ?? null);
        $labels = $trainingFrames->labelsFor($frames);
        $days = collect($frames)
            ->groupBy(fn (array $frame): string => $frame['camera'].' '.$frame['observed_at']->toDateString())
            ->sortKeys()
            ->map(fn (Collection $day): array => [
                'camera' => $day->first()['camera'],
                'date' => $day->first()['observed_at']->toDateString(),
                'deer' => $day->where('kind', 'deer')->count(),
                'person' => $day->where('kind', 'person')->count(),
                'animal' => $day->where('kind', 'animal')->count(),
                'empty' => $day->where('kind', 'empty')->count(),
                'unlabeled' => $day->reject(fn (array $frame): bool => isset($labels[$frame['file']]))->count(),
            ])
            ->values()
            ->all();

        $agreement = [];
        DeerTrainingFrameLabel::query()
            ->when($data['camera'] ?? null, fn ($query, $camera) => $query->where('camera', $camera))
            ->whereBetween('observed_at', [$from->utc(), $to->utc()])
            ->toBase()
            ->selectRaw('detector_kind, label, count(*) as frames')
            ->groupBy('detector_kind', 'label')
            ->get()
            ->each(function (object $row) use (&$agreement): void {
                $agreement[$row->detector_kind][$row->label] = (int) $row->frames;
            });

        return Response::structured([
            'from' => $from->utc()->toIso8601String(),
            'to' => $to->utc()->toIso8601String(),
            'photos' => count($frames),
            'unlabeled' => count($frames) - count($labels),
            'days' => $days,
            'detector_kind_vs_label' => $agreement,
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'camera' => $schema->string()->description('Camera stream key, such as camera-01. Defaults to all cameras.'),
            'from' => $schema->string()->description('ISO 8601 start. Defaults to 30 days before "to".'),
            'to' => $schema->string()->description('ISO 8601 end. Defaults to now.'),
        ];
    }
}
