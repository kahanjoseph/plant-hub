<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const CAT_LABEL = 'a1;mammalia;carnivora;felidae;felis;catus;domestic cat';
const WHITE_TAIL_LABEL = 'b2;mammalia;artiodactyla;cervidae;odocoileus;virginianus;white-tailed deer';
const BLANK_LABEL = 'c3;;;;;;blank';

beforeEach(function (): void {
    $this->travelTo('2026-12-23 12:00:00');
    $this->photoFolder = sys_get_temp_dir().DIRECTORY_SEPARATOR.'deer-photos-'.Str::uuid();
    config(['deer.training_frames_path' => $this->photoFolder, 'deer.fence.timezone' => 'America/New_York']);
});

afterEach(function (): void {
    File::deleteDirectory($this->photoFolder);
});

/** Save a photo the way detect.py does and return its file name. */
function savePhoto(string $root, string $observedAt, string $kind, string $topGuess): string
{
    $moment = Carbon::parse($observedAt);
    $file = 'camera-01_'.$moment->format('Ymd\THis')."_000_{$kind}.jpg";
    $folder = "{$root}/camera-01/{$moment->toDateString()}";
    File::ensureDirectoryExists($folder);
    File::put("{$folder}/{$file}", 'JPEG');
    File::append("{$folder}/frames.jsonl", json_encode([
        'file' => $file,
        'camera' => 'camera-01',
        'observed_at' => $observedAt,
        'kind' => $kind,
        'guesses' => [['label' => $topGuess, 'score' => 0.8], ['label' => WHITE_TAIL_LABEL, 'score' => 0.06]],
    ])."\n");

    return $file;
}

it('shows training photos only to verified accounts', function (): void {
    $photo = route('deer.training-photo', savePhoto($this->photoFolder, '2026-12-21T17:00:00Z', 'animal', CAT_LABEL));
    foreach ([route('deer.training-photos'), $photo] as $url) {
        auth()->logout();
        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->unverified()->create())->get($url)->assertRedirect(route('verification.notice'));
    }

    $this->actingAs(User::factory()->create())->get($photo)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    $this->get(route('deer.training-photo', 'frames.jsonl'))->assertNotFound();
});

it('filters photos by species and counts each species', function (): void {
    $cat = savePhoto($this->photoFolder, '2026-12-21T17:00:00Z', 'animal', CAT_LABEL);
    savePhoto($this->photoFolder, '2026-12-21T17:01:00Z', 'deer', WHITE_TAIL_LABEL);
    savePhoto($this->photoFolder, '2026-12-21T17:02:00Z', 'deer', BLANK_LABEL);
    savePhoto($this->photoFolder, '2026-12-21T17:03:00Z', 'empty', BLANK_LABEL);

    $this->withoutVite()->actingAs(User::factory()->create())
        ->get(route('deer.training-photos', ['species' => 'Domestic cat']))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('deer/TrainingPhotos')
            ->where('species', [
                ['name' => 'Domestic cat', 'count' => 1],
                ['name' => 'Empty', 'count' => 1],
                ['name' => 'Possible deer', 'count' => 1],
                ['name' => 'White-tailed deer', 'count' => 1],
            ])
            ->has('photos.data', 1)
            ->where('photos.data.0.file', $cat));
});

it('filters photos by yard date and time', function (array $filters, array $expected): void {
    $photos = [
        'dec 20 noon' => savePhoto($this->photoFolder, '2026-12-20T17:00:00Z', 'animal', CAT_LABEL),
        'dec 20 11pm' => savePhoto($this->photoFolder, '2026-12-21T04:00:00Z', 'animal', CAT_LABEL),
        'dec 21 5am' => savePhoto($this->photoFolder, '2026-12-21T10:00:00Z', 'animal', CAT_LABEL),
        'dec 21 11pm' => savePhoto($this->photoFolder, '2026-12-22T04:00:00Z', 'animal', CAT_LABEL),
    ];

    $this->withoutVite()->actingAs(User::factory()->create())
        ->get(route('deer.training-photos', $filters))
        ->assertInertia(fn (AssertableInertia $page) => $page->where(
            'photos.data',
            fn ($shown): bool => $shown->pluck('file')->all() === array_map(fn (string $name): string => $photos[$name], $expected),
        ));
})->with([
    'a date' => [['date' => '2026-12-20'], ['dec 20 11pm', 'dec 20 noon']],
    'a date and start time' => [['date' => '2026-12-20', 'from' => '13:00'], ['dec 20 11pm']],
    'one whole night' => [['date' => '2026-12-20', 'from' => '18:00', 'to' => '08:00'], ['dec 21 5am', 'dec 20 11pm']],
    'every night' => [['from' => '18:00', 'to' => '08:00'], ['dec 21 11pm', 'dec 21 5am', 'dec 20 11pm']],
    'every morning' => [['to' => '08:00'], ['dec 21 5am']],
]);

it('keeps the filters when moving to older photos', function (): void {
    foreach (range(0, 48) as $minute) {
        savePhoto($this->photoFolder, Carbon::parse('2026-12-21T17:00:00Z')->addMinutes($minute)->toIso8601String(), 'animal', CAT_LABEL);
    }
    $this->withoutVite()->actingAs(User::factory()->create());

    $this->get(route('deer.training-photos', ['date' => '2026-12-21']))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('photos.data', 48)
            ->where('photos.next_page_url', route('deer.training-photos', ['date' => '2026-12-21', 'page' => 2])));
    $this->get(route('deer.training-photos', ['date' => '2026-12-21', 'page' => 2]))
        ->assertInertia(fn (AssertableInertia $page) => $page->has('photos.data', 1));
});
