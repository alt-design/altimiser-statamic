<?php

use AltDesign\Altimiser\Integrations\AltSeo;
use AltDesign\Altimiser\Integrations\AltSeoSettings;
use AltDesign\Altimiser\Tests\Panel\PanelTestCase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Testing\TestResponse;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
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
    File::delete(resource_path('addons/alt-seo.yaml'));
    socialAltSeo(true);
});

afterEach(function () {
    File::deleteDirectory($this->scratch);
    File::deleteDirectory(base_path('content/alt-seo'));
    File::delete(resource_path('addons/alt-seo.yaml'));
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

it('reads a localised page image through its origin, and a revert leaves the localisation with no value of its own', function () {
    $sites = [
        'fr' => ['name' => 'French', 'locale' => 'fr_FR', 'url' => '/'],
        'en' => ['name' => 'English', 'locale' => 'en_GB', 'url' => '/en/'],
    ];
    config()->set('statamic.system.multisite', true);
    Site::setSites($sites);
    Stache::sites(array_keys($sites));
    Collection::make('pages')->routes(['fr' => '/{slug}', 'en' => '/en/{slug}'])->sites(['fr', 'en'])->save();
    socialPageBlueprint();
    $inherited = socialImage('inherited.png');
    $chosen = socialImage('chosen.png');
    $origin = Entry::make()->collection('pages')->locale('en')->slug('about')->data(['title' => 'About', 'alt_seo_social_image' => 'altimiser/inherited.png']);
    $origin->save();
    $localised = Entry::make()->collection('pages')->locale('fr')->origin($origin)->slug('about')->data(['title' => 'A propos']);
    $localised->save();

    $result = sendSocial('social_image.page', 'https://example.test/about', $chosen, current: $inherited);

    expect($result['status'])->toBe('applied')
        ->and($result['from'])->toBe($inherited)
        ->and(Entry::find($localised->id())->get('alt_seo_social_image'))->toBe('altimiser/chosen.png');

    $reverted = sendSocial('social_image.page', 'https://example.test/about', null, revert: true, current: $chosen);
    $after = Entry::find($localised->id());

    expect($reverted['status'])->toBe('applied')
        ->and($after->get('alt_seo_social_image'))->toBeNull()
        ->and($after->value('alt_seo_social_image'))->toBe('altimiser/inherited.png');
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


function socialStore(string $source): void
{
    $store = Mockery::mock(AltSeoSettings::class)->makePartial();
    $store->shouldReceive('source')->andReturn($source);
    app()->instance(AltSeoSettings::class, $store);
}

function socialResources(?array $settings = null): array
{
    $path = resource_path('addons/alt-seo.yaml');

    if ($settings !== null) {
        File::ensureDirectoryExists(dirname($path));
        File::put($path, YAML::dump($settings));
    }

    return is_file($path) ? YAML::parse(file_get_contents($path)) : [];
}

/**
 * @param  array<string, string>  $files
 */
function socialRepository(array $files, ?string $preCommitHook = null): string
{
    $directory = sys_get_temp_dir().'/altimiser-social-repo-'.uniqid();

    foreach ($files as $path => $contents) {
        File::ensureDirectoryExists(dirname("{$directory}/{$path}"));
        File::put("{$directory}/{$path}", $contents);
    }

    File::ensureDirectoryExists($directory);

    foreach ([['init', '--initial-branch=main'], ['config', 'user.email', 'test@example.com'], ['config', 'user.name', 'Test'], ['add', '.'], ['commit', '--allow-empty', '-m', 'Initial']] as $arguments) {
        Process::path($directory)->run(['git', ...$arguments])->throw();
    }

    if ($preCommitHook !== null) {
        File::put("{$directory}/.git/hooks/pre-commit", $preCommitHook);
        chmod("{$directory}/.git/hooks/pre-commit", 0755);
    }

    app()->setBasePath($directory);
    config()->set('altimiser.git.enabled', true);
    config()->set('altimiser.git.push', false);
    config()->set('altimiser.git.binary', 'git');
    config()->set('altimiser.git.message', '[BOT] Altimiser: :check on :url');
    config()->set('altimiser.git.author', 'Altimiser <altimiser@alt-design.net>');

    return $directory;
}

function socialGit(string $directory, string ...$arguments): string
{
    return trim(Process::path($directory)->run(['git', ...$arguments])->output());
}

it('writes to the resources file when Alt SEO reads its settings there, leaving the old file alone', function () {
    socialStore(AltSeoSettings::RESOURCES);
    $id = socialImage('a-calm-harbour-14.png');
    socialSettings(['alt_seo_meta_title_default' => 'old']);
    socialResources(['alt_seo_meta_title_default' => '{title}']);

    $result = sendSocial('social_image.site', 'https://example.test/', $id);

    expect($result['status'])->toBe('applied')
        ->and($result['location']['file'])->toBe('resources/addons/alt-seo.yaml')
        ->and(socialResources())->toBe(['alt_seo_meta_title_default' => '{title}', 'alt_seo_social_image_default' => 'altimiser/a-calm-harbour-14.png'])
        ->and(socialSettings())->toBe(['alt_seo_meta_title_default' => 'old']);
});

it('creates the resources file from the old one when it is absent, without touching the old one', function () {
    socialStore(AltSeoSettings::RESOURCES);
    $id = socialImage('a-calm-harbour-14.png');
    socialSettings(['alt_seo_meta_title_default' => '{title}', 'alt_seo_asset_container' => 'assets']);
    $legacy = file_get_contents(base_path('content/alt-seo/settings.yaml'));

    $result = sendSocial('social_image.site', 'https://example.test/', $id);

    expect($result['status'])->toBe('applied')
        ->and(socialResources())->toBe([
            'alt_seo_meta_title_default' => '{title}',
            'alt_seo_asset_container' => 'assets',
            'alt_seo_social_image_default' => 'altimiser/a-calm-harbour-14.png',
        ])
        ->and(file_get_contents(base_path('content/alt-seo/settings.yaml')))->toBe($legacy);
});

it('reads the default from the resources file, not the old one, when both exist', function () {
    socialStore(AltSeoSettings::RESOURCES);
    $id = socialImage('a-calm-harbour-14.png');
    socialSettings(['alt_seo_social_image_default' => 'altimiser/chosen.png']);
    socialResources(['alt_seo_meta_title_default' => '{title}']);

    $result = sendSocial('social_image.site', 'https://example.test/', $id);

    expect($result['status'])->toBe('applied');
});

it('clears the default from the resources file on a revert and removes nothing else', function () {
    socialStore(AltSeoSettings::RESOURCES);
    $id = socialImage('a-calm-harbour-14.png');
    socialResources(['alt_seo_social_image_default' => 'altimiser/a-calm-harbour-14.png', 'alt_seo_meta_title_default' => '{title}']);

    $result = sendSocial('social_image.site', 'https://example.test/', null, revert: true, current: $id);

    expect($result['status'])->toBe('applied')
        ->and(socialResources())->toBe(['alt_seo_meta_title_default' => '{title}']);
});

it('reports the file it would write on a dry run and writes nothing', function () {
    socialStore(AltSeoSettings::RESOURCES);
    $id = socialImage('a-calm-harbour-14.png');

    $result = sendSocial('social_image.site', 'https://example.test/', $id, dryRun: true);

    expect($result['status'])->toBe('applied')
        ->and($result['location']['file'])->toBe('resources/addons/alt-seo.yaml')
        ->and(socialResources())->toBe([]);
});

it('writes nothing where the settings are in the database or the store is not known', function (string $source, string $reason) {
    socialStore($source);
    $id = socialImage('a-calm-harbour-14.png');

    $applied = sendSocial('social_image.site', 'https://example.test/', $id);
    $dryRun = sendSocial('social_image.site', 'https://example.test/', $id, dryRun: true);
    $reverted = sendSocial('social_image.site', 'https://example.test/', null, revert: true, current: $id);

    expect($applied)->toMatchArray(['status' => 'skipped', 'reason' => $reason])
        ->and($dryRun['reason'])->toBe($reason)
        ->and($reverted['reason'])->toBe($reason)
        ->and(socialSettings())->toBe([])
        ->and(socialResources())->toBe([]);
})->with([
    'database' => [AltSeoSettings::DATABASE, 'settings_in_database'],
    'unknown' => [AltSeoSettings::UNKNOWN, 'settings_store_unknown'],
]);

it('still sets a page image where the settings are in the database', function () {
    socialStore(AltSeoSettings::DATABASE);
    socialPageBlueprint();
    $entry = socialEntry();
    $id = socialImage('a-calm-harbour-14.png');

    $result = sendSocial('social_image.page', 'https://example.test/about', $id);

    expect($result['status'])->toBe('applied')
        ->and(Entry::find($entry)->get('alt_seo_social_image'))->toBe('altimiser/a-calm-harbour-14.png');
});

it('lists content.social_images on health only where the settings are in a file', function (string $source, bool $listed) {
    socialStore($source);

    $capabilities = socialCapabilities();

    expect(in_array('content.social_images', $capabilities, true))->toBe($listed);
})->with([
    'legacy' => [AltSeoSettings::LEGACY, true],
    'resources' => [AltSeoSettings::RESOURCES, true],
    'database' => [AltSeoSettings::DATABASE, false],
    'unknown' => [AltSeoSettings::UNKNOWN, false],
]);

it('commits a resources file it creates', function () {
    socialStore(AltSeoSettings::RESOURCES);
    $directory = socialRepository(['content/alt-seo/settings.yaml' => "alt_seo_meta_title_default: '{title}'\n"]);
    $id = socialImage('a-calm-harbour-14.png');

    $result = sendSocial('social_image.site', 'https://example.test/', $id);

    expect($result['status'])->toBe('applied')
        ->and($result['location']['file'])->toBe('resources/addons/alt-seo.yaml')
        ->and($result['location'])->toHaveKey('commit')
        ->and(socialGit($directory, 'show', '--name-only', '--pretty=format:', 'HEAD'))->toBe('resources/addons/alt-seo.yaml')
        ->and(socialGit($directory, 'status', '--porcelain'))->toBe('');

    File::deleteDirectory($directory);
});

it('commits an edit to a tracked resources file and refuses one with uncommitted changes', function () {
    socialStore(AltSeoSettings::RESOURCES);
    $directory = socialRepository(['resources/addons/alt-seo.yaml' => "alt_seo_meta_title_default: '{title}'\n"]);
    $id = socialImage('a-calm-harbour-14.png');
    File::put("{$directory}/resources/addons/alt-seo.yaml", "alt_seo_meta_title_default: edited\n");

    $dirty = sendSocial('social_image.site', 'https://example.test/', $id);

    socialGit($directory, 'checkout', '--', 'resources/addons/alt-seo.yaml');
    $clean = sendSocial('social_image.site', 'https://example.test/', $id);

    expect($dirty['reason'])->toBe('git_dirty')
        ->and($clean['status'])->toBe('applied')
        ->and(socialGit($directory, 'status', '--porcelain'))->toBe('');

    File::deleteDirectory($directory);
});

it('puts the file back exactly as it was when the commit fails', function () {
    socialStore(AltSeoSettings::RESOURCES);
    $original = "# Edited by hand\nalt_seo_meta_title_default: \"{title}\"\n\nalt_seo_asset_container:   assets\n";
    $directory = socialRepository(['resources/addons/alt-seo.yaml' => $original], "#!/bin/sh\nexit 1\n");
    $id = socialImage('a-calm-harbour-14.png');

    $result = sendSocial('social_image.site', 'https://example.test/', $id);

    expect($result['status'])->toBe('failed')
        ->and(file_get_contents("{$directory}/resources/addons/alt-seo.yaml"))->toBe($original)
        ->and(socialGit($directory, 'status', '--porcelain'))->toBe('');

    File::deleteDirectory($directory);
});

it('removes a settings file it created when the commit fails', function () {
    socialStore(AltSeoSettings::RESOURCES);
    $directory = socialRepository(['README.md' => 'x'], "#!/bin/sh\nexit 1\n");
    $id = socialImage('a-calm-harbour-14.png');

    $result = sendSocial('social_image.site', 'https://example.test/', $id);

    expect($result['status'])->toBe('failed')
        ->and(is_file("{$directory}/resources/addons/alt-seo.yaml"))->toBeFalse();

    File::deleteDirectory($directory);
});

it('uses the container in the settings to clear a page image on a site with several containers', function () {
    AssetContainer::make('other')->disk('social_images')->save();
    socialSettings(['alt_seo_asset_container' => 'other']);
    socialPageBlueprint(container: null);
    $entry = socialEntry(['alt_seo_social_image' => 'elsewhere.png']);
    $id = socialImage('elsewhere.png', 'other');
    $current = 'other::elsewhere.png';

    $result = sendSocial('social_image.page', 'https://example.test/about', null, revert: true, current: $current);

    expect($result['status'])->toBe('applied')
        ->and(Entry::find($entry)->get('alt_seo_social_image'))->toBeNull();
});

it('refuses to clear an entry title on a revert', function () {
    config()->set('altimiser.content_checks', [...config('altimiser.content_checks'), 'h1.missing']);
    socialPageBlueprint();
    $entry = socialEntry();

    $result = sendSocial('h1.missing', 'https://example.test/about', null, revert: true, current: 'About');

    expect($result)->toMatchArray(['status' => 'skipped', 'reason' => 'not_clearable'])
        ->and(Entry::find($entry)->get('title'))->toBe('About');
});

it('leaves a field holding a template alone on a revert even when it renders to what was written', function () {
    socialPageBlueprint();
    $entry = socialEntry(['alt_seo_meta_description' => '{title} and more']);

    $result = sendSocial('meta_description.missing', 'https://example.test/about', null, revert: true, current: 'About and more');

    expect($result)->toMatchArray(['status' => 'skipped', 'reason' => 'value_changed'])
        ->and(Entry::find($entry)->get('alt_seo_meta_description'))->toBe('{title} and more');
});

it('still clears a field holding exactly what was written on a revert', function () {
    socialPageBlueprint();
    $entry = socialEntry(['alt_seo_meta_description' => 'About and more']);

    $result = sendSocial('meta_description.missing', 'https://example.test/about', null, revert: true, current: 'About and more');

    expect($result['status'])->toBe('applied')
        ->and(Entry::find($entry)->get('alt_seo_meta_description'))->toBeNull();
});

it('reads Alt SEO before 1.7 from its old file, even where Statamic has addon settings', function () {
    expect((new AltSeoSettings(AltSeoBefore17Settings::class))->source())->toBe(AltSeoSettings::LEGACY)
        ->and((new AltSeoSettings(AltSeoFrom17Settings::class))->source())->toBe(AltSeoSettings::RESOURCES);
});

class AltSeoBefore17Settings {}

class AltSeoFrom17Settings
{
    public static function addonSettingsSupported(): bool
    {
        return true;
    }
}
