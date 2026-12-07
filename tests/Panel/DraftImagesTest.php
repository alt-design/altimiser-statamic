<?php

use AltDesign\Altimiser\Tests\Panel\PanelTestCase;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Statamic\Contracts\Entries\Entry as DraftEntry;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Stache;
use Symfony\Component\Yaml\Yaml;

uses(PanelTestCase::class);

beforeEach(function () {
    $this->scratch = sys_get_temp_dir().'/altimiser-draft-images-'.uniqid();

    foreach (['containers', 'collections', 'entries', 'blueprints/collections/pages', 'public/altimiser'] as $directory) {
        File::ensureDirectoryExists("{$this->scratch}/{$directory}");
    }

    Stache::store('asset-containers')->directory("{$this->scratch}/containers");
    Stache::store('collections')->directory("{$this->scratch}/collections");
    Stache::store('entries')->directory("{$this->scratch}/entries");
    Blueprint::setDirectory("{$this->scratch}/blueprints");

    config()->set('altimiser.secret', 'shared-secret');
    config()->set('altimiser.git.enabled', false);
    config()->set('filesystems.disks.draft_images', [
        'driver' => 'local',
        'root' => "{$this->scratch}/public",
        'url' => '/assets',
        'visibility' => 'public',
    ]);

    AssetContainer::make('assets')->disk('draft_images')->save();
    Collection::make('pages')->routes('/{slug}')->save();
});

afterEach(function () {
    File::deleteDirectory($this->scratch);
});

/** @param  array<string, array<string, mixed>>  $fields */
function pagesBlueprint(array $fields): void
{
    $fields = collect(['title' => ['type' => 'text'], ...$fields])
        ->map(fn (array $field, string $handle): array => ['handle' => $handle, 'field' => $field])
        ->values()
        ->all();

    File::put(test()->scratch.'/blueprints/collections/pages/page.yaml', Yaml::dump(['title' => 'Page', 'tabs' => ['main' => ['sections' => [['fields' => $fields]]]]], 10));
}

function libraryImage(string $name): string
{
    $image = imagecreatetruecolor(4, 4);
    ob_start();
    imagepng($image);
    File::put(test()->scratch."/public/altimiser/{$name}", (string) ob_get_clean());

    $asset = AssetContainer::find('assets')->makeAsset("altimiser/{$name}");
    $asset->set('alt', 'A loft room');
    $asset->save();

    return $asset->id();
}

function postDraft(array $images): TestResponse
{
    $body = json_encode([
        'reference' => 'idea-42',
        'title' => 'Loft conversion costs',
        'body' => "Intro.\n\n## How long it takes\n\nA few weeks.",
        'collection' => 'pages',
        'images' => $images,
    ]);
    $timestamp = time();

    return test()->call('POST', '/!/altimiser/drafts', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_ALTIMISER_TIMESTAMP' => (string) $timestamp,
        'HTTP_X_ALTIMISER_SIGNATURE' => 'sha256='.hash_hmac('sha256', "{$timestamp}\n{$body}", 'shared-secret'),
    ], $body);
}

function sendDraft(array $images): array
{
    return postDraft($images)->assertOk()->json();
}

function savedDraft(): DraftEntry
{
    return Entry::query()->where('collection', 'pages')->where('altimiser_idea', 'idea-42')->first();
}

it('puts the featured image in the image field and a body image under its heading in Bard', function () {
    pagesBlueprint([
        'content' => ['type' => 'bard', 'container' => 'assets'],
        'gallery' => ['type' => 'assets', 'container' => 'assets'],
        'featured_image' => ['type' => 'assets', 'container' => 'assets', 'max_files' => 1],
    ]);
    $featured = libraryImage('a-bright-loft-12.png');
    $calendar = libraryImage('a-calendar-13.png');

    $response = sendDraft([
        ['asset' => $featured, 'place' => 'featured', 'alt' => 'A bright loft room'],
        ['asset' => $calendar, 'place' => 'How long it takes', 'alt' => 'A calendar'],
    ]);

    $draft = savedDraft();
    $content = collect($draft->get('content'));

    expect($response['status'])->toBe('created')
        ->and($response)->not->toHaveKey('message')
        ->and($draft->get('featured_image'))->toBe('altimiser/a-bright-loft-12.png')
        ->and($draft->get('gallery'))->toBeNull()
        ->and($content->pluck('type')->all())->toBe(['paragraph', 'heading', 'paragraph', 'paragraph'])
        ->and($content[2]['content'][0])->toBe(['type' => 'image', 'attrs' => ['src' => "asset::{$calendar}", 'alt' => 'A calendar']])
        ->and($draft->published())->toBeFalse();
});

it('shows the alt text sent with a body image in Bard, not the one on the asset', function () {
    pagesBlueprint(['content' => ['type' => 'bard', 'container' => 'assets']]);
    $calendar = libraryImage('a-calendar-13.png');

    sendDraft([['asset' => $calendar, 'place' => 'How long it takes', 'alt' => 'A calendar']]);

    $html = (string) savedDraft()->augmentedValue('content')->value();

    expect($html)->toContain('alt="A calendar"')
        ->and($html)->not->toContain('A loft room');
});

it('links a body image in Markdown, and says where the featured image is when there is no field for it', function () {
    pagesBlueprint(['content' => ['type' => 'markdown']]);
    $featured = libraryImage('a-bright-loft-12.png');
    $calendar = libraryImage('a-calendar-13.png');

    $response = sendDraft([
        ['asset' => $featured, 'place' => 'featured', 'alt' => 'A bright loft room'],
        ['asset' => $calendar, 'place' => 'How long it takes', 'alt' => 'A calendar'],
    ]);

    expect(savedDraft()->get('content'))->toBe("Intro.\n\n## How long it takes\n\n![A calendar](</assets/altimiser/a-calendar-13.png>)\n\nA few weeks.")
        ->and($response['message'])->toBe('The featured image is in the asset library at altimiser/a-bright-loft-12.png, as the Page blueprint has no image field for it.');
});

it('marks a body image a Bard field without an image button cannot hold, and leaves out one that is not there', function () {
    pagesBlueprint(['content' => ['type' => 'bard', 'buttons' => ['bold', 'italic']]]);
    $calendar = libraryImage('a-calendar-13.png');

    $response = sendDraft([
        ['asset' => $calendar, 'place' => 'How long it takes', 'alt' => 'A calendar'],
        ['asset' => 'assets::altimiser/nowhere.png', 'place' => 'featured', 'alt' => 'Nothing'],
    ]);

    expect(json_encode(savedDraft()->get('content')))->toContain('[IMAGE: a-calendar-13.png]')
        ->and($response['message'])->toContain('assets::altimiser/nowhere.png is not in the asset library')
        ->and($response['message'])->toContain('marked in the text where it goes');
});

it('refuses more images than a draft has places for', function () {
    pagesBlueprint(['content' => ['type' => 'markdown']]);

    postDraft(array_fill(0, 5, ['asset' => 'assets::a.png', 'place' => 'featured']))->assertUnprocessable();
});
