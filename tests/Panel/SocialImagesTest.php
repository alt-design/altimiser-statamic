<?php

use AltDesign\Altimiser\Integrations\AltSeo;
use AltDesign\Altimiser\Tests\Panel\PanelTestCase;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Stache;
use Statamic\Facades\YAML;

uses(PanelTestCase::class);

beforeEach(function () {
    $this->scratch = sys_get_temp_dir().'/altimiser-social-images-'.uniqid();

    foreach (['containers', 'collections', 'entries', 'blueprints/collections/pages', 'public/altimiser', 'public/other'] as $directory) {
        File::ensureDirectoryExists("{$this->scratch}/{$directory}");
    }

    Stache::store('asset-containers')->directory("{$this->scratch}/containers");
    Stache::store('collections')->directory("{$this->scratch}/collections");
    Stache::store('entries')->directory("{$this->scratch}/entries");
    Blueprint::setDirectory("{$this->scratch}/blueprints");

    config()->set('altimiser.secret', 'shared-secret');
    config()->set('altimiser.git.enabled', false);
    config()->set('filesystems.disks.social_images', [
        'driver' => 'local',
        'root' => "{$this->scratch}/public",
        'url' => '/assets',
        'visibility' => 'public',
    ]);

    AssetContainer::make('assets')->disk('social_images')->save();
    Collection::make('pages')->routes('/{slug}')->save();
    File::deleteDirectory(base_path('content/alt-seo'));
    socialAltSeo(true);
});

afterEach(function () {
    File::deleteDirectory($this->scratch);
    File::deleteDirectory(base_path('content/alt-seo'));
});

function socialAltSeo(bool $installed): void
{
    $altSeo = Mockery::mock(AltSeo::class)->makePartial();
    $altSeo->shouldReceive('installed')->andReturn($installed);
    $altSeo->shouldReceive('version')->andReturn($installed ? '1.5.2' : null);
    $altSeo->shouldReceive('schemaEnabled')->andReturn(false);
    $altSeo->shouldReceive('defaults')->andReturn(['title' => null, 'description' => null]);
    app()->instance(AltSeo::class, $altSeo);
}

function socialImage(string $name, string $container = 'assets'): string
{
    $image = imagecreatetruecolor(4, 4);
    ob_start();
    imagepng($image);
    $folder = $container === 'assets' ? 'altimiser' : 'other';
    File::put(test()->scratch."/public/{$folder}/{$name}", (string) ob_get_clean());

    $asset = AssetContainer::find($container)->makeAsset("{$folder}/{$name}");
    $asset->save();

    return $asset->id();
}

function socialSettings(?array $settings = null): array
{
    $path = base_path('content/alt-seo/settings.yaml');

    if ($settings !== null) {
        File::ensureDirectoryExists(dirname($path));
        File::put($path, YAML::dump($settings));
    }

    return is_file($path) ? YAML::parse(file_get_contents($path)) : [];
}

function socialPageBlueprint(bool $withField = true, ?string $container = 'assets'): void
{
    $fields = [['handle' => 'title', 'field' => ['type' => 'text']]];

    if ($withField) {
        $fields[] = ['handle' => 'alt_seo_social_image', 'field' => ['type' => 'assets', 'max_files' => 1, 'container' => $container]];
    }

    File::put(test()->scratch.'/blueprints/collections/pages/page.yaml', YAML::dump(['title' => 'Page', 'tabs' => ['main' => ['sections' => [['fields' => $fields]]]]]));
}

function socialEntry(array $data = []): string
{
    $entry = Entry::make()->collection('pages')->slug('about')->data(['title' => 'About', ...$data]);
    $entry->save();

    return $entry->id();
}

function sendSocial(string $check, string $url, ?string $value, bool $revert = false, bool $dryRun = false, ?string $current = null): array
{
    $body = json_encode([
        'dry_run' => $dryRun,
        'changes' => [[
            'id' => 'c1',
            'check' => $check,
            'url' => $url,
            'target' => ['selector' => 'meta[property="og:image"]', 'attribute' => 'content'],
            'current_value' => $current,
            'suggested_value' => $value,
            'revert' => $revert,
        ]],
    ]);

    return postSocial('changes', $body)->assertOk()->json('results.0');
}

function postSocial(string $path, string $body): TestResponse
{
    $timestamp = time();

    return test()->call('POST', "/!/altimiser/{$path}", [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_ALTIMISER_TIMESTAMP' => (string) $timestamp,
        'HTTP_X_ALTIMISER_SIGNATURE' => 'sha256='.hash_hmac('sha256', "{$timestamp}\n{$body}", 'shared-secret'),
    ], $body);
}

function socialCapabilities(): array
{
    $timestamp = time();

    return test()->call('GET', '/!/altimiser/health', [], [], [], [
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_ALTIMISER_TIMESTAMP' => (string) $timestamp,
        'HTTP_X_ALTIMISER_SIGNATURE' => 'sha256='.hash_hmac('sha256', "{$timestamp}\n", 'shared-secret'),
    ])->assertOk()->json('capabilities');
}

it('writes the site default, keeping the other settings', function () {
    socialSettings(['alt_seo_meta_title_default' => '{title}']);
    $id = socialImage('a-calm-harbour-14.png');

    $result = sendSocial('social_image.site', 'https://example.test/', $id);

    expect($result['status'])->toBe('applied')
        ->and($result['to'])->toBe($id)
        ->and($result)->not->toHaveKey('from')
        ->and($result['location'])->toMatchArray(['type' => 'settings', 'key' => 'alt_seo_social_image_default', 'file' => 'content/alt-seo/settings.yaml'])
        ->and(socialSettings())->toBe([
            'alt_seo_meta_title_default' => '{title}',
            'alt_seo_social_image_default' => 'altimiser/a-calm-harbour-14.png',
        ]);
});

it('creates the settings file when there is none', function () {
    $id = socialImage('a-calm-harbour-14.png');

    sendSocial('social_image.site', 'https://example.test/', $id);

    expect(socialSettings())->toBe(['alt_seo_social_image_default' => 'altimiser/a-calm-harbour-14.png']);
});

it('reports a default that is already this image as already applied', function () {
    $id = socialImage('a-calm-harbour-14.png');
    socialSettings(['alt_seo_social_image_default' => 'altimiser/a-calm-harbour-14.png']);

    $result = sendSocial('social_image.site', 'https://example.test/', $id);

    expect($result['status'])->toBe('already_applied');
});

it('leaves a different default alone', function () {
    $id = socialImage('a-calm-harbour-14.png');
    socialSettings(['alt_seo_social_image_default' => 'altimiser/chosen.png']);

    $result = sendSocial('social_image.site', 'https://example.test/', $id);

    expect($result['status'])->toBe('skipped')
        ->and($result['reason'])->toBe('default_present')
        ->and(socialSettings()['alt_seo_social_image_default'])->toBe('altimiser/chosen.png');
});

it('refuses an image outside the container Alt SEO reads from', function () {
    AssetContainer::make('other')->disk('social_images')->save();
    $id = socialImage('elsewhere.png', 'other');

    $result = sendSocial('social_image.site', 'https://example.test/', $id);

    expect($result['reason'])->toBe('wrong_container')
        ->and(socialSettings())->toBe([]);
});

it('follows the container named in the Alt SEO settings', function () {
    AssetContainer::make('other')->disk('social_images')->save();
    socialSettings(['alt_seo_asset_container' => 'other']);
    $id = socialImage('elsewhere.png', 'other');

    $result = sendSocial('social_image.site', 'https://example.test/', $id);

    expect($result['status'])->toBe('applied')
        ->and(socialSettings()['alt_seo_social_image_default'])->toBe('other/elsewhere.png');
});

it('skips the site default when the image is not in the library', function () {
    $result = sendSocial('social_image.site', 'https://example.test/', 'assets::altimiser/nowhere.png');

    expect($result['reason'])->toBe('not_found');
});

it('skips the site default when Alt SEO is not installed', function () {
    socialAltSeo(false);
    $id = socialImage('a-calm-harbour-14.png');

    $result = sendSocial('social_image.site', 'https://example.test/', $id);

    expect($result['reason'])->toBe('no_alt_seo')
        ->and(socialSettings())->toBe([]);
});

it('clears the site default on a revert with no value, and puts an earlier one back', function () {
    $id = socialImage('a-calm-harbour-14.png');
    socialSettings(['alt_seo_social_image_default' => 'altimiser/a-calm-harbour-14.png', 'alt_seo_meta_title_default' => '{title}']);

    $cleared = sendSocial('social_image.site', 'https://example.test/', null, revert: true, current: $id);

    expect($cleared['status'])->toBe('applied')
        ->and($cleared['from'])->toBe($id)
        ->and($cleared)->not->toHaveKey('to')
        ->and(socialSettings())->toBe(['alt_seo_meta_title_default' => '{title}']);

    $earlier = socialImage('earlier.png');
    socialSettings(['alt_seo_social_image_default' => 'altimiser/a-calm-harbour-14.png']);

    $restored = sendSocial('social_image.site', 'https://example.test/', $earlier, revert: true, current: $id);

    expect($restored['from'])->toBe($id)
        ->and($restored['to'])->toBe($earlier)
        ->and(socialSettings()['alt_seo_social_image_default'])->toBe('altimiser/earlier.png');
});

it('leaves a default or a page image changed since alone on a revert', function () {
    $ours = socialImage('a-calm-harbour-14.png');
    socialImage('their-own.png');
    socialSettings(['alt_seo_social_image_default' => 'altimiser/their-own.png']);
    socialPageBlueprint();
    $entry = socialEntry(['alt_seo_social_image' => 'altimiser/their-own.png']);

    $site = sendSocial('social_image.site', 'https://example.test/', null, revert: true, current: $ours);
    $page = sendSocial('social_image.page', 'https://example.test/about', null, revert: true, current: $ours);

    expect($site)->toMatchArray(['status' => 'skipped', 'reason' => 'value_changed'])
        ->and($page)->toMatchArray(['status' => 'skipped', 'reason' => 'value_changed'])
        ->and(socialSettings()['alt_seo_social_image_default'])->toBe('altimiser/their-own.png')
        ->and(Entry::find($entry)->get('alt_seo_social_image'))->toBe('altimiser/their-own.png');
});

it('reports a clearing revert as already applied when there is no default', function () {
    $result = sendSocial('social_image.site', 'https://example.test/', null, revert: true);

    expect($result['status'])->toBe('already_applied');
});

it('writes nothing on a dry run but reports what would happen', function () {
    $id = socialImage('a-calm-harbour-14.png');

    $site = sendSocial('social_image.site', 'https://example.test/', $id, dryRun: true);

    socialPageBlueprint();
    socialEntry();
    $page = sendSocial('social_image.page', 'https://example.test/about', $id, dryRun: true);

    expect($site['status'])->toBe('applied')
        ->and($site['to'])->toBe($id)
        ->and($page['status'])->toBe('applied')
        ->and($page['to'])->toBe($id)
        ->and(socialSettings())->toBe([])
        ->and(Entry::query()->where('collection', 'pages')->first()->get('alt_seo_social_image'))->toBeNull();
});

it('sets a page image and puts the earlier one back on a revert', function () {
    socialPageBlueprint();
    $entry = socialEntry();
    $id = socialImage('a-calm-harbour-14.png');

    $result = sendSocial('social_image.page', 'https://example.test/about', $id);

    expect($result['status'])->toBe('applied')
        ->and($result['to'])->toBe($id)
        ->and($result['location'])->toMatchArray(['type' => 'entry', 'id' => $entry, 'collection' => 'pages', 'field' => 'alt_seo_social_image'])
        ->and(Entry::find($entry)->get('alt_seo_social_image'))->toBe('altimiser/a-calm-harbour-14.png');

    $cleared = sendSocial('social_image.page', 'https://example.test/about', null, revert: true, current: $id);

    expect($cleared['from'])->toBe($id)
        ->and(Entry::find($entry)->get('alt_seo_social_image'))->toBeNull();

    $earlier = socialImage('earlier.png');
    $restored = sendSocial('social_image.page', 'https://example.test/about', $earlier, revert: true, current: null);

    expect($restored['status'])->toBe('applied')
        ->and(Entry::find($entry)->get('alt_seo_social_image'))->toBe('altimiser/earlier.png');
});

it('reports a page already holding the image as already applied', function () {
    socialPageBlueprint();
    socialEntry(['alt_seo_social_image' => 'altimiser/a-calm-harbour-14.png']);
    $id = socialImage('a-calm-harbour-14.png');

    expect(sendSocial('social_image.page', 'https://example.test/about', $id)['status'])->toBe('already_applied');
});

it('skips a page whose blueprint has no social image field, or one for another container', function () {
    $id = socialImage('a-calm-harbour-14.png');
    socialEntry();

    socialPageBlueprint(withField: false);
    $without = sendSocial('social_image.page', 'https://example.test/about', $id);

    AssetContainer::make('other')->disk('social_images')->save();
    socialPageBlueprint(container: 'other');
    $elsewhere = sendSocial('social_image.page', 'https://example.test/about', $id);

    expect($without['reason'])->toBe('no_field')
        ->and($elsewhere['reason'])->toBe('no_field');
});

it('skips a page that does not exist', function () {
    socialPageBlueprint();
    $id = socialImage('a-calm-harbour-14.png');

    expect(sendSocial('social_image.page', 'https://example.test/missing', $id)['reason'])->toBe('not_found');
});

it('leaves a page image that is different', function () {
    socialPageBlueprint();
    $entry = socialEntry(['alt_seo_social_image' => 'altimiser/chosen.png']);
    $id = socialImage('a-calm-harbour-14.png');

    $result = sendSocial('social_image.page', 'https://example.test/about', $id);

    expect($result['reason'])->toBe('value_changed')
        ->and(Entry::find($entry)->get('alt_seo_social_image'))->toBe('altimiser/chosen.png');
});

it('lists content.social_images on health only where Alt SEO is installed and images are accepted', function () {
    AssetContainer::find('assets')->delete();
    $without = socialCapabilities();
    AssetContainer::make('assets')->disk('social_images')->save();

    $withAltSeo = socialCapabilities();
    socialAltSeo(false);
    $withoutAltSeo = socialCapabilities();

    expect($without)->not->toContain('content.social_images')
        ->and($withAltSeo)->toContain('content.social_images')
        ->and($withoutAltSeo)->toContain('content.images')
        ->not->toContain('content.social_images');
});
