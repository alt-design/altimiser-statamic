<?php

use AltDesign\Altimiser\AdvertisedChecks;
use AltDesign\Altimiser\Altimiser;
use AltDesign\Altimiser\Applying\LinkApplier;
use AltDesign\Altimiser\Collections;
use AltDesign\Altimiser\Globals;
use AltDesign\Altimiser\Integrations\AltSeo;
use Composer\InstalledVersions;
use Statamic\Fields\Field;

/** An Alt SEO whose answers we choose, since the test harness has none installed. */
function altSeoReporting(bool $installed, bool $schemaEnabled, ?string $version = null): AltSeo
{
    $altSeo = Mockery::mock(AltSeo::class)->makePartial();
    $altSeo->shouldReceive('installed')->andReturn($installed);
    $altSeo->shouldReceive('schemaEnabled')->andReturn($schemaEnabled);
    $altSeo->shouldReceive('version')->andReturn($version);

    return $altSeo;
}

it('does not offer structured data when there is nowhere to write it', function () {
    // Advertising a check we cannot honour is worse than not offering it: the
    // central service would spend a model call per collection and then refuse
    // every one of them at the last moment.
    $checks = (new AdvertisedChecks(altSeoReporting(installed: true, schemaEnabled: false)))->all();

    expect($checks)->not->toContain('structured_data.missing')
        ->and($checks)->not->toContain('rich_result.article')
        ->and($checks)->toContain('meta_description.too_short');
});

it('offers structured data once the schema field exists', function () {
    $checks = (new AdvertisedChecks(altSeoReporting(installed: true, schemaEnabled: true)))->all();

    expect($checks)->toContain('structured_data.missing')
        ->and($checks)->toContain('rich_result.article')
        ->and($checks)->not->toContain('rich_result.breadcrumb');
});

it('withholds template checks when template patching is off', function () {
    config()->set('altimiser.patch_templates', false);

    $checks = (new AdvertisedChecks(altSeoReporting(installed: true, schemaEnabled: true)))->all();

    expect($checks)->not->toContain('image.not_lazy_loaded');
});

it('reports what Alt SEO on this site can do', function () {
    // Nothing installed in the harness, which is itself the answer worth giving:
    // a site without the addon is unable rather than misconfigured.
    $state = app(AltSeo::class)->state();

    expect($state)->toHaveKeys(['installed', 'version', 'schema_enabled', 'collection_blueprints'])
        ->and($state['installed'])->toBeFalse()
        ->and($state['schema_enabled'])->toBeFalse()
        ->and($state['version'])->toBeNull();
});

it('reports the version composer actually installed', function () {
    // Not a literal in the controller: a hand-maintained number drifts from the
    // tag, which is how the receiver came to announce a 0.4.0 that was never
    // released.
    expect((new Altimiser)->version())
        ->toBe(InstalledVersions::getPrettyVersion('alt-design/altimiser-statamic'));
});

it('reports nothing about defaults when Alt SEO is absent', function () {
    // The test harness has no Alt SEO, so this is also the real answer for any
    // site running the receiver on its own.
    expect((new AltSeo)->defaults())->toBe(['title' => null, 'description' => null]);
});

it('treats a blank default as no default', function () {
    // Alt SEO falls back to the page title followed by the site name when the
    // setting is empty, which is the arrangement we would ask for anyway. Only
    // a value somebody typed can be wrong.
    $altSeo = Mockery::mock(AltSeo::class)->makePartial();
    $altSeo->shouldReceive('installed')->andReturn(true);

    expect($altSeo->defaults()['title'])->toBeNull();
});

it('says a loop over a collection renders only where the site allows the tag', function () {
    $collections = new Collections;

    // Statamic's default: the tag is refused in content, and the list in the
    // markup renders empty.
    expect($collections->loopable('partners'))->toBeFalse();

    config()->set('statamic.antlers.allowedContentTags', ['@default', 'collection:*']);

    expect($collections->loopable('partners'))->toBeTrue();

    config()->set('statamic.antlers.allowedContentTags', ['@default', 'collection:news:*']);

    expect($collections->loopable('partners'))->toBeFalse()
        ->and($collections->loopable('news'))->toBeTrue();

    config()->set('statamic.antlers.guardedContentTags', ['collection:news:*']);

    expect($collections->loopable('news'))->toBeFalse();
});

it('reports only the single line globals that hold a value', function () {
    $fields = [
        'telephone' => new Field('telephone', ['type' => 'text', 'display' => 'Telephone']),
        'address' => new Field('address', ['type' => 'textarea', 'display' => 'Address']),
        'fax' => new Field('fax', ['type' => 'text', 'display' => 'Fax']),
    ];

    // A textarea can hold a line break, which breaks the JSON string it lands
    // in, and an empty field has nothing for a page to show.
    expect((new Globals)->fields($fields, [
        'telephone' => ' +44 (0)7825 123035 ',
        'address' => "Octagon Point\n5 Cheapside",
        'fax' => '',
    ]))->toBe([
        ['handle' => 'telephone', 'display' => 'Telephone', 'value' => '+44 (0)7825 123035'],
    ]);
});

it('offers to link mentions, through the link applier', function () {
    $checks = (new AdvertisedChecks(altSeoReporting(installed: true, schemaEnabled: true)))->all();

    expect($checks)->toContain('link.opportunity')
        ->and(app(LinkApplier::class)->supports('link.opportunity'))->toBeTrue()
        ->and(app(LinkApplier::class)->supports('title.too_long'))->toBeFalse();
});

it('reports the entry fields markup can read a value from, and how to write each one', function () {
    $fields = [
        'title' => new Field('title', ['type' => 'text', 'display' => 'Title']),
        'alt_seo_meta_title' => new Field('alt_seo_meta_title', ['type' => 'text']),
        'feature_image' => new Field('feature_image', ['type' => 'assets', 'max_files' => 1, 'display' => 'Feature Image']),
        'gallery' => new Field('gallery', ['type' => 'assets', 'display' => 'Gallery']),
        'start_date' => new Field('start_date', ['type' => 'date', 'display' => 'Starts']),
        'open_between' => new Field('open_between', ['type' => 'date', 'mode' => 'range']),
        'venue' => new Field('venue', ['type' => 'text', 'display' => 'Venue']),
        'seats' => new Field('seats', ['type' => 'integer', 'display' => 'Seats']),
        'writer' => new Field('writer', ['type' => 'entries', 'max_items' => 1, 'display' => 'Writer']),
        'writers' => new Field('writers', ['type' => 'entries', 'display' => 'Writers']),
        'editor' => new Field('editor', ['type' => 'users', 'max_items' => 1, 'display' => 'Editor']),
        'content' => new Field('content', ['type' => 'bard', 'display' => 'Content']),
    ];

    expect((new Collections)->values($fields))->toBe([
        ['variable' => 'feature_image:permalink', 'display' => 'Feature Image', 'type' => 'assets'],
        ['variable' => "start_date | format('Y-m-d')", 'display' => 'Starts', 'type' => 'date'],
        ['variable' => 'venue', 'display' => 'Venue', 'type' => 'text'],
        ['variable' => 'seats', 'display' => 'Seats', 'type' => 'integer'],
        ['variable' => 'writer:title', 'display' => 'Writer', 'type' => 'entries'],
        ['variable' => 'editor:name', 'display' => 'Editor', 'type' => 'users'],
    ]);
});
