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
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Symfony\Component\HttpKernel\Exception\HttpException;

#[IsDestructive]
#[Description('Permanently delete a sighting\'s saved video clip to free space. The sighting itself is kept.')]
class DeleteDeerClip extends Tool
{
    use PresentsSightings;

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate(['id' => ['required', 'integer']]);
        $sighting = DeerSighting::query()->with('camera')->whereKey($data['id'])->first();
        if ($sighting === null) {
            return Response::error("There is no deer sighting {$data['id']}.");
        }
        if ($sighting->clip_status !== 'ready') {
            return Response::error("Sighting {$sighting->id} has no saved clip (its clip is {$sighting->clip_status}).");
        }

        try {
            $sighting->deleteClip();
        } catch (HttpException $exception) {
            return Response::error($exception->getMessage());
        }

        return Response::structured($this->presentSighting($sighting));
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
