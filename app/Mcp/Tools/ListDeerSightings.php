<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\PresentsSightings;
use App\Models\DeerSighting;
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
#[Description('List deer sightings, newest first, with optional filters. Set kind to list visits by people or other animals instead. Times are UTC.')]
class ListDeerSightings extends Tool
{
    use PresentsSightings;

    public function handle(Request $request): ResponseFactory
    {
        $data = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'kind' => ['nullable', Rule::in(DeerSighting::KINDS)],
            'review_status' => ['nullable', 'in:unreviewed,confirmed,false-positive,manual'],
            'min_confidence' => ['nullable', 'numeric', 'between:0,1'],
            'has_clip' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'between:1,50'],
        ]);
        $page = (int) ($data['page'] ?? 1);
        $perPage = (int) ($data['per_page'] ?? 20);

        $sightings = DeerSighting::query()
            ->with('camera')
            ->where('kind', $data['kind'] ?? 'deer')
            ->when($data['from'] ?? null, fn ($query, $from) => $query->where('started_at', '>=', CarbonImmutable::parse($from)->utc()))
            ->when($data['to'] ?? null, fn ($query, $to) => $query->where('started_at', '<=', CarbonImmutable::parse($to)->utc()))
            ->when($data['review_status'] ?? null, fn ($query, $status) => $query->where('review_status', $status))
            ->when(isset($data['min_confidence']), fn ($query) => $query->where('confidence', '>=', (float) $data['min_confidence']))
            ->when(isset($data['has_clip']), fn ($query) => $query->where('clip_status', $data['has_clip'] ? '=' : '!=', 'ready'))
            ->latest('started_at')
            ->latest('id')
            ->skip(($page - 1) * $perPage)
            ->take($perPage + 1)
            ->get();

        return Response::structured([
            'sightings' => $sightings->take($perPage)->map(fn (DeerSighting $sighting): array => $this->presentSighting($sighting))->values()->all(),
            'page' => $page,
            'has_more' => $sightings->count() > $perPage,
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()->description('Only sightings that started at or after this ISO 8601 time.'),
            'to' => $schema->string()->description('Only sightings that started at or before this ISO 8601 time.'),
            'kind' => $schema->string()->enum(DeerSighting::KINDS)->default('deer'),
            'review_status' => $schema->string()->enum(['unreviewed', 'confirmed', 'false-positive', 'manual']),
            'min_confidence' => $schema->number()->description('Lowest detector confidence, 0 to 1.'),
            'has_clip' => $schema->boolean()->description('True for sightings with a saved clip, false for those without.'),
            'page' => $schema->integer()->min(1)->default(1),
            'per_page' => $schema->integer()->min(1)->max(50)->default(20),
        ];
    }
}
