<?php

use App\Mcp\Servers\DeerServer;
use App\Mcp\Tools\LabelTrainingFrames;
use App\Mcp\Tools\ListTrainingFrames;
use App\Mcp\Tools\TrainingFramesSummary;
use App\Mcp\Tools\ViewTrainingFrames;
use App\Models\DeerTrainingFrameLabel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const DEER_GUESS = 'a1;mammalia;cetartiodactyla;cervidae;odocoileus;virginianus;white-tailed deer';

/**
 * Write photos and their frames.jsonl the way detect.py lays them out, and point the app at them.
 *
 * @param  array<string, array{kind: string, observed_at: string, deer_score?: float, on_disk?: bool}>  $frames
 */
function trainingFrames(array $frames): string
{
    $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'deer-frames-'.Str::uuid();
    config(['deer.training_frames_path' => $root]);
    foreach ($frames as $file => $frame) {
        $folder = $root.'/camera-01/'.substr($frame['observed_at'], 0, 10);
        File::ensureDirectoryExists($folder);
        if ($frame['on_disk'] ?? true) {
            File::put("{$folder}/{$file}", "JPEG {$file}");
        }
        File::append("{$folder}/frames.jsonl", json_encode([
            'file' => $file,
            'camera' => 'camera-01',
            'observed_at' => $frame['observed_at'],
            'kind' => $frame['kind'],
            'guesses' => [['label' => DEER_GUESS, 'score' => $frame['deer_score'] ?? 0.0]],
        ])."\n");
    }

    return $root;
}

it('lists unlabeled uncertain deer photos still on disk, newest first', function (): void {
    $this->travelTo('2026-12-08 12:00:00');
    $root = trainingFrames([
        'camera-01_20261207T031522_480_deer.jpg' => ['kind' => 'deer', 'observed_at' => '2026-12-07T03:15:22.480+00:00', 'deer_score' => 0.08],
        'camera-01_20261207T041000_000_deer.jpg' => ['kind' => 'deer', 'observed_at' => '2026-12-07T04:10:00+00:00', 'deer_score' => 0.12],
        'camera-01_20261207T050000_000_deer.jpg' => ['kind' => 'deer', 'observed_at' => '2026-12-07T05:00:00+00:00', 'deer_score' => 0.9],
        'camera-01_20261207T060000_000_deer.jpg' => ['kind' => 'deer', 'observed_at' => '2026-12-07T06:00:00+00:00', 'deer_score' => 0.1, 'on_disk' => false],
        'camera-01_20261207T070000_000_animal.jpg' => ['kind' => 'animal', 'observed_at' => '2026-12-07T07:00:00+00:00'],
        'camera-01_20261208T010000_000_deer.jpg' => ['kind' => 'deer', 'observed_at' => '2026-12-08T01:00:00+00:00', 'deer_score' => 0.2],
    ]);
    File::append("{$root}/camera-01/2026-12-07/frames.jsonl", '{"file": "camera-01_2026');
    DeerTrainingFrameLabel::factory()->create(['file' => 'camera-01_20261208T010000_000_deer.jpg']);

    try {
        $response = DeerServer::tool(ListTrainingFrames::class, [
            'detector_kind' => 'deer',
            'review' => 'unlabeled',
            'max_deer_score' => 0.5,
        ]);

        $response->assertOk()->assertStructuredContentPaths([
            'total' => 2,
            'frames.0.file' => 'camera-01_20261207T041000_000_deer.jpg',
            'frames.0.deer_score' => 0.12,
            'frames.1.file' => 'camera-01_20261207T031522_480_deer.jpg',
        ]);
    } finally {
        File::deleteDirectory($root);
    }
});

it('shows each requested photo with its details and notes the ones that are gone', function (): void {
    $root = trainingFrames([
        'camera-01_20261207T031522_480_deer.jpg' => ['kind' => 'deer', 'observed_at' => '2026-12-07T03:15:22.480+00:00', 'deer_score' => 0.08],
    ]);
    File::put("{$root}/secret.jpg", 'SECRET');

    try {
        $response = DeerServer::tool(ViewTrainingFrames::class, ['files' => [
            'camera-01_20261207T031522_480_deer.jpg',
            'camera-01_20261201T000000_000_deer.jpg',
            '../secret.jpg',
        ]]);

        $response->assertOk()
            ->assertSee([
                base64_encode('JPEG camera-01_20261207T031522_480_deer.jpg'),
                '"detector_kind":"deer"',
                'camera-01_20261201T000000_000_deer.jpg: not found',
                '../secret.jpg: not found',
            ])
            ->assertDontSee(base64_encode('SECRET'));
    } finally {
        File::deleteDirectory($root);
    }
});

it('saves labels with the photo details, replaces earlier labels and skips unknown photos', function (): void {
    $root = trainingFrames([
        'camera-01_20261207T031522_480_deer.jpg' => ['kind' => 'deer', 'observed_at' => '2026-12-07T03:15:22.480+00:00'],
    ]);
    $earlier = DeerTrainingFrameLabel::factory()->notDeer()->create(['file' => 'camera-01_20261101T000000_000_animal.jpg']);

    try {
        $response = DeerServer::tool(LabelTrainingFrames::class, ['labels' => [
            ['file' => 'camera-01_20261207T031522_480_deer.jpg', 'label' => 'deer', 'deer_count' => 2, 'notes' => 'doe and fawn'],
            ['file' => $earlier->file, 'label' => 'unusable', 'notes' => 'fogged lens'],
            ['file' => 'camera-01_20261201T000000_000_deer.jpg', 'label' => 'empty'],
        ]]);

        $response->assertOk()->assertStructuredContentPaths([
            'saved' => ['camera-01_20261207T031522_480_deer.jpg', $earlier->file],
            'not_found' => ['camera-01_20261201T000000_000_deer.jpg'],
        ]);
        $this->assertDatabaseHas('deer_training_frame_labels', [
            'file' => 'camera-01_20261207T031522_480_deer.jpg',
            'camera' => 'camera-01',
            'detector_kind' => 'deer',
            'label' => 'deer',
            'deer_count' => 2,
        ]);
        expect($earlier->refresh())->label->toBe('unusable')->notes->toBe('fogged lens');
        expect(DeerTrainingFrameLabel::query()->count())->toBe(2);
    } finally {
        File::deleteDirectory($root);
    }
});

it('rejects a deer count on a photo not labeled deer', function (): void {
    $root = trainingFrames([
        'camera-01_20261207T031522_480_deer.jpg' => ['kind' => 'deer', 'observed_at' => '2026-12-07T03:15:22.480+00:00'],
    ]);

    try {
        $response = DeerServer::tool(LabelTrainingFrames::class, ['labels' => [
            ['file' => 'camera-01_20261207T031522_480_deer.jpg', 'label' => 'empty', 'deer_count' => 1],
        ]]);

        $response->assertHasErrors(['deer_count field is prohibited']);
        expect(DeerTrainingFrameLabel::query()->count())->toBe(0);
    } finally {
        File::deleteDirectory($root);
    }
});

it('summarizes photos per day and compares detector kinds with labels, including pruned photos', function (): void {
    $this->travelTo('2026-12-08 12:00:00');
    $root = trainingFrames([
        'camera-01_20261207T031522_480_deer.jpg' => ['kind' => 'deer', 'observed_at' => '2026-12-07T03:15:22.480+00:00'],
        'camera-01_20261207T041000_000_deer.jpg' => ['kind' => 'deer', 'observed_at' => '2026-12-07T04:10:00+00:00'],
        'camera-01_20261207T070000_000_empty.jpg' => ['kind' => 'empty', 'observed_at' => '2026-12-07T07:00:00+00:00'],
    ]);
    DeerTrainingFrameLabel::factory()->notDeer()->create([
        'file' => 'camera-01_20261207T031522_480_deer.jpg',
        'observed_at' => '2026-12-07 03:15:22',
    ]);
    DeerTrainingFrameLabel::factory()->create(['file' => 'camera-01_20261120T010000_000_deer.jpg', 'observed_at' => '2026-11-20 01:00:00']);

    try {
        $response = DeerServer::tool(TrainingFramesSummary::class);

        $response->assertOk()->assertStructuredContentPaths([
            'photos' => 3,
            'unlabeled' => 2,
            'days' => [['camera' => 'camera-01', 'date' => '2026-12-07', 'deer' => 2, 'person' => 0, 'animal' => 0, 'empty' => 1, 'unlabeled' => 2]],
            'detector_kind_vs_label' => ['deer' => ['deer' => 1, 'other-animal' => 1]],
        ]);
    } finally {
        File::deleteDirectory($root);
    }
});
