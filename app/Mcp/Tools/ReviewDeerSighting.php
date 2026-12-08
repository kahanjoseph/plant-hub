<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\PresentsSightings;
use App\Models\DeerSighting;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[IsIdempotent]
#[Description('Mark a detected deer sighting as confirmed or as a false positive. Sightings entered by hand cannot be reviewed.')]
class ReviewDeerSighting extends Tool
{
    use PresentsSightings;

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'id' => ['required', 'integer'],
            'review_status' => ['required', 'in:confirmed,false-positive'],
        ]);
        $sighting = DeerSighting::query()->with('camera')->whereKey($data['id'])->first();
        if ($sighting === null) {
            return Response::error("There is no deer sighting {$data['id']}.");
        }
        if ($sighting->review_status === 'manual') {
            return Response::error('This sighting was entered manually, so there is no detection to review.');
        }

        $sighting->update(['review_status' => $data['review_status']]);

        return Response::structured($this->presentSighting($sighting));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('The sighting id.')->required(),
            'review_status' => $schema->string()->enum(['confirmed', 'false-positive'])->required(),
        ];
    }
}
