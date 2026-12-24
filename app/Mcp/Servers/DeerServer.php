<?php

namespace App\Mcp\Servers;

use App\Mcp\Prompts\ReviewTrainingFrames;
use App\Mcp\Tools\DeerActivitySummary;
use App\Mcp\Tools\DeerArchiveCoverage;
use App\Mcp\Tools\DeerStorageStatus;
use App\Mcp\Tools\DeleteDeerClip;
use App\Mcp\Tools\GetDeerSighting;
use App\Mcp\Tools\LabelTrainingFrames;
use App\Mcp\Tools\ListDeerSightings;
use App\Mcp\Tools\ListTrainingFrames;
use App\Mcp\Tools\RecordMissedSighting;
use App\Mcp\Tools\ReviewDeerSighting;
use App\Mcp\Tools\TrainingFramesSummary;
use App\Mcp\Tools\ViewTrainingFrames;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('Deer')]
#[Version('1.0.0')]
#[Instructions(<<<'TEXT'
    Deer sightings and training photos from the yard camera.

    A sighting is one visit the detector confirmed (or one entered by hand, review_status "manual"). Review a detected
    sighting as "confirmed" or "false-positive". Clips are saved video of each sighting; the camera archive keeps only
    the last 48 hours, so missed deer can be recorded only within that window.

    Visits by people and other animals are recorded too, with kind "person" or "animal". They never alert or turn on
    the fence.

    Training photos are frames the detector kept to train a better deer model, sorted by SpeciesNet into deer, person,
    animal or empty. Deer photos are kept at a very low score on purpose, so many are wrong. Labels saved with
    label-training-frames record what a photo really shows and outlive the photo itself.

    All times are UTC ISO 8601.
    TEXT)]
class DeerServer extends Server
{
    protected array $tools = [
        ListDeerSightings::class,
        GetDeerSighting::class,
        DeerActivitySummary::class,
        DeerArchiveCoverage::class,
        DeerStorageStatus::class,
        ReviewDeerSighting::class,
        RecordMissedSighting::class,
        DeleteDeerClip::class,
        TrainingFramesSummary::class,
        ListTrainingFrames::class,
        ViewTrainingFrames::class,
        LabelTrainingFrames::class,
    ];

    protected array $resources = [];

    protected array $prompts = [
        ReviewTrainingFrames::class,
    ];
}
