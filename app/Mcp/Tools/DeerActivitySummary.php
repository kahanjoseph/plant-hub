<?php

namespace App\Mcp\Tools;

use App\Models\DeerSighting;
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
#[Description('Summarize deer activity over a period: sightings per day and per hour, review outcomes, false-positive rate by trigger rule and how confident the detector was.')]
class DeerActivitySummary extends Tool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'timezone' => ['nullable', 'timezone:all'],
        ]);
        $timezone = $data['timezone'] ?? config()->string('app.timezone');
        $to = isset($data['to']) ? CarbonImmutable::parse($data['to'])->utc() : now()->toImmutable()->utc();
        $from = isset($data['from']) ? CarbonImmutable::parse($data['from'])->utc() : $to->subDays(7);
        if ($from->gt($to) || $from->diffInDays($to) > 366) {
            return Response::error('The period must run forwards and cover at most 366 days.');
        }

        $sightings = DeerSighting::query()->where('kind', 'deer')->whereBetween('started_at', [$from, $to])->orderBy('started_at')->get();
        $perDay = [];
        $perHour = array_fill(0, 24, 0);
        foreach ($sightings as $sighting) {
            $local = $sighting->started_at->setTimezone($timezone);
            $perDay[$local->toDateString()] = ($perDay[$local->toDateString()] ?? 0) + 1;
            $perHour[$local->hour]++;
        }

        $detected = $sightings->where('review_status', '!=', 'manual');

        return Response::structured([
            'from' => $from->toIso8601String(),
            'to' => $to->toIso8601String(),
            'timezone' => $timezone,
            'total' => $sightings->count(),
            'by_review_status' => $sightings->countBy('review_status')->all(),
            'per_day' => $perDay,
            'per_hour' => $perHour,
            'by_trigger_rule' => $detected->groupBy(fn (DeerSighting $sighting): string => $sighting->trigger_rule ?? 'unknown')
                ->map(function ($group): array {
                    $confirmed = $group->where('review_status', 'confirmed')->count();
                    $falsePositives = $group->where('review_status', 'false-positive')->count();

                    return [
                        'sightings' => $group->count(),
                        'confirmed' => $confirmed,
                        'false_positive' => $falsePositives,
                        'false_positive_rate' => $confirmed + $falsePositives === 0 ? null : round($falsePositives / ($confirmed + $falsePositives), 3),
                    ];
                })->all(),
            'confidence' => [
                'at_least_90_percent' => $detected->where('confidence', '>=', 0.9)->count(),
                '80_to_90_percent' => $detected->where('confidence', '>=', 0.8)->where('confidence', '<', 0.9)->count(),
                '70_to_80_percent' => $detected->where('confidence', '>=', 0.7)->where('confidence', '<', 0.8)->count(),
                'below_70_percent' => $detected->where('confidence', '<', 0.7)->whereNotNull('confidence')->count(),
            ],
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()->description('ISO 8601 start. Defaults to 7 days before "to".'),
            'to' => $schema->string()->description('ISO 8601 end. Defaults to now.'),
            'timezone' => $schema->string()->description('IANA timezone for days and hours, such as America/New_York. Defaults to UTC.'),
        ];
    }
}
