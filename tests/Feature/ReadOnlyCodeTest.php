<?php

use AltDesign\Altimiser\AdvertisedChecks;
use AltDesign\Altimiser\Applying\AssetApplier;
use AltDesign\Altimiser\Applying\ChangeDispatcher;
use AltDesign\Altimiser\Applying\ChangeRequest;
use AltDesign\Altimiser\Applying\GitRepository;
use AltDesign\Altimiser\Applying\ImageDimensions;
use AltDesign\Altimiser\Applying\PatchApplier;
use AltDesign\Altimiser\Applying\RobotsApplier;
use AltDesign\Altimiser\Applying\TemplateApplier;
use AltDesign\Altimiser\Applying\TemplateLocator;
use AltDesign\Altimiser\Applying\TemplatePatcher;
use AltDesign\Altimiser\CodeWritability;
use AltDesign\Altimiser\Http\Controllers\HealthController;
use AltDesign\Altimiser\Integrations\AltSeo;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Statamic\Facades\Asset;

beforeEach(function () {
    $this->relative = 'tests/tmp/readonly-code';
    $this->views = base_path($this->relative);
    $this->file = $this->views.'/page.antlers.html';

    File::deleteDirectory($this->views);
    File::makeDirectory($this->views, recursive: true);
    File::put($this->file, '<section><img src="/hero.jpg" alt="Hero"></section>');

    config()->set('altimiser.patch_templates', true);
    config()->set('altimiser.template_paths', [$this->relative]);
    config()->set('altimiser.patch_paths', [$this->relative]);
    config()->set('altimiser.template_checks', ['image.not_lazy_loaded']);
    config()->set('altimiser.git.enabled', true);
    config()->set('altimiser.code_writable', null);

    $this->madePublic = ! is_dir(base_path('public'));
    File::ensureDirectoryExists(base_path('public'));
});

afterEach(function () {
    @chmod($this->views, 0755);
    File::deleteDirectory($this->views);

    if ($this->madePublic) {
        File::deleteDirectory(base_path('public'));
    }
});

function roUnwritable(string $directory): void
{
    chmod($directory, 0555);
}

function roRunningAsRoot(): bool
{
    return function_exists('posix_geteuid') && posix_geteuid() === 0;
}

function roAdvertised(): array
{
    $altSeo = Mockery::mock(AltSeo::class)->makePartial();
    $altSeo->shouldReceive('schemaEnabled')->andReturn(true);

    return (new AdvertisedChecks($altSeo))->all();
}

function roLazyChange(string $check = 'image.not_lazy_loaded'): ChangeRequest
{
    return new ChangeRequest(
        id: 'abc',
        check: $check,
        url: 'https://example.com/about',
        target: ['selector' => 'img[src="/hero.jpg"]', 'attribute' => 'loading', 'match' => '/hero.jpg'],
        currentValue: null,
        suggestedValue: 'lazy',
    );
}

function roUntouchedGit(): GitRepository
{
    $git = Mockery::mock(GitRepository::class);
    $git->shouldReceive('enabled')->andReturn(true);
    $git->shouldNotReceive('isAvailable');
    $git->shouldNotReceive('isClean');
    $git->shouldNotReceive('commit');

    return $git;
}

function roTemplateApplier(GitRepository $git): TemplateApplier
{
    return new TemplateApplier(new TemplatePatcher, app(TemplateLocator::class), $git, app(ImageDimensions::class));
}

it('offers the code fixes while the code can be written', function () {
    expect(roAdvertised())->toContain('image.not_lazy_loaded', 'site.robots_missing', 'title.missing');
});

it('stops offering the fixes that edit code when told the code is read-only', function () {
    config()->set('altimiser.code_writable', false);

    $checks = roAdvertised();

    expect($checks)->not->toContain('image.not_lazy_loaded', 'site.robots_missing', 'sitemap.not_declared_in_robots')
        ->and($checks)->toContain('title.missing', 'meta_description.too_short', 'image.alt_missing', 'link.opportunity', 'structured_data.missing');
});

it('lets the override say the code is writable whatever the folders say', function () {
    roUnwritable($this->views);
    config()->set('altimiser.code_writable', true);

    expect(roAdvertised())->toContain('image.not_lazy_loaded');
})->skip(fn () => roRunningAsRoot(), 'root can write anywhere');

it('detects folders it cannot write to and stops offering template fixes', function () {
    roUnwritable($this->views);

    $code = new CodeWritability;

    expect($code->templates())->toBeFalse()
        ->and($code->patches())->toBeFalse()
        ->and(roAdvertised())->not->toContain('image.not_lazy_loaded')
        ->and(roAdvertised())->toContain('title.missing');
})->skip(fn () => roRunningAsRoot(), 'root can write anywhere');

it('reads the override from a string such as an env value', function () {
    config()->set('altimiser.code_writable', 'false');

    expect((new CodeWritability)->templates())->toBeFalse();

    config()->set('altimiser.code_writable', '1');

    expect((new CodeWritability)->templates())->toBeTrue();
});

it('does not withhold code fixes just because git is off', function () {
    config()->set('altimiser.git.enabled', false);

    expect((new CodeWritability)->templates())->toBeTrue()
        ->and(roAdvertised())->toContain('image.not_lazy_loaded');
});

it('ignores a configured folder that does not exist', function () {
    config()->set('altimiser.patch_paths', [$this->relative, 'resources/blueprints-that-are-not-here']);

    expect((new CodeWritability)->patches())->toBeTrue();
});

it('says in the health report what it can write', function () {
    config()->set('altimiser.code_writable', false);

    $capabilities = (fn () => $this->capabilities())->call(new HealthController);

    expect($capabilities)->not->toContain('template.patch')
        ->and($capabilities)->toContain('content.update')
        ->and(app(CodeWritability::class)->state())->toBe(['templates' => false, 'patches' => false, 'robots' => false, 'forced' => false]);
});

it('advertises template patching again when the code is writable', function () {
    $capabilities = (fn () => $this->capabilities())->call(new HealthController);

    expect($capabilities)->toContain('template.patch');
});

it('skips a template change on a read-only site and leaves the file alone', function () {
    config()->set('altimiser.code_writable', false);
    $before = File::get($this->file);

    $result = roTemplateApplier(roUntouchedGit())->apply(roLazyChange(), dryRun: false)->toArray();

    expect($result['status'])->toBe('skipped')
        ->and($result['reason'])->toBe('code_read_only')
        ->and(File::get($this->file))->toBe($before);
});

it('skips a template change on a read-only site when previewing too', function () {
    config()->set('altimiser.code_writable', false);

    expect(roTemplateApplier(roUntouchedGit())->apply(roLazyChange(), dryRun: true)->toArray()['reason'])->toBe('code_read_only');
});

it('skips a template change when the folder really cannot be written', function () {
    roUnwritable($this->views);

    $result = roTemplateApplier(roUntouchedGit())->apply(roLazyChange(), dryRun: false)->toArray();

    expect($result['status'])->toBe('skipped')
        ->and($result['reason'])->toBe('code_read_only');
})->skip(fn () => roRunningAsRoot(), 'root can write anywhere');

it('returns the skipped result through the dispatcher rather than an exception', function () {
    config()->set('altimiser.code_writable', false);

    $results = (new ChangeDispatcher([roTemplateApplier(roUntouchedGit())]))->dispatch([roLazyChange()], dryRun: false);

    expect($results[0]['status'])->toBe('skipped')
        ->and($results[0]['reason'])->toBe('code_read_only');
});

it('skips alt text for an image with no asset on a read-only site rather than failing', function () {
    config()->set('altimiser.code_writable', false);
    config()->set('altimiser.asset_checks', ['image.alt_missing']);

    $assets = Mockery::mock();
    $assets->shouldReceive('findByUrl')->andReturn(null);
    Asset::swap($assets);

    $change = new ChangeRequest(
        id: 'alt-1',
        check: 'image.alt_missing',
        url: 'https://example.com/',
        target: ['match' => '/hero.jpg'],
        currentValue: null,
        suggestedValue: 'A hero image.',
    );

    $result = (new AssetApplier(roUntouchedGit(), roTemplateApplier(roUntouchedGit())))->apply($change, dryRun: false)->toArray();

    expect($result['status'])->toBe('skipped')
        ->and($result['reason'])->toBe('code_read_only');
});

it('skips a robots.txt change on a read-only site and writes nothing', function () {
    config()->set('altimiser.code_writable', false);

    $change = new ChangeRequest(
        id: 'robots-1',
        check: 'site.robots_missing',
        url: 'https://example.com/',
        target: [],
        currentValue: null,
        suggestedValue: 'https://example.com/sitemap.xml',
    );

    $result = (new RobotsApplier(roUntouchedGit()))->apply($change, dryRun: false)->toArray();

    expect($result['status'])->toBe('skipped')
        ->and($result['reason'])->toBe('code_read_only')
        ->and(is_file(base_path('public/robots.txt')))->toBeFalse();
});

it('refuses an agent patch on a read-only site without running git', function () {
    config()->set('altimiser.code_writable', false);
    Process::fake();

    $patch = "diff --git a/{$this->relative}/page.antlers.html b/{$this->relative}/page.antlers.html\n--- a/{$this->relative}/page.antlers.html\n+++ b/{$this->relative}/page.antlers.html\n@@ -1 +1 @@\n-x\n+y\n";

    $result = (new PatchApplier(roUntouchedGit()))->apply($patch, 'Fixes');

    expect($result['status'])->toBe('skipped')
        ->and($result['reason'])->toBe('code_read_only');

    Process::assertNothingRan();
});
