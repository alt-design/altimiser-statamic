<?php

use AltDesign\Altimiser\Applying\AssetApplier;
use AltDesign\Altimiser\Applying\ChangeRequest;
use AltDesign\Altimiser\Applying\CollectionSchema;
use AltDesign\Altimiser\Applying\ContentApplier;
use AltDesign\Altimiser\Applying\ContentResolver;
use AltDesign\Altimiser\Applying\FieldResolver;
use AltDesign\Altimiser\Applying\GitRepository;
use AltDesign\Altimiser\Applying\LinkApplier;
use AltDesign\Altimiser\Applying\RecordFile;
use AltDesign\Altimiser\Applying\TemplateApplier;
use AltDesign\Altimiser\Applying\ValueResolver;
use AltDesign\Altimiser\Linking\MentionLinker;
use Illuminate\Support\Facades\File;
use Statamic\Facades\Asset;
use Statamic\Fields\Field;

beforeEach(function () {
    config()->set('altimiser.fields', ['meta_description' => ['seo_description'], 'image' => ['alt']]);
    config()->set('altimiser.git.enabled', true);
    config()->set('statamic.git.enabled', false);

    File::deleteDirectory(base_path('tests/tmp/readonly'));
    File::ensureDirectoryExists(base_path('tests/tmp/readonly'));
});

afterEach(function () {
    File::deleteDirectory(base_path('tests/tmp/readonly'));
});

function roGitThatMustNotBeAsked(bool $enabled): GitRepository
{
    $git = Mockery::mock(GitRepository::class);
    $git->shouldReceive('enabled')->andReturn($enabled);
    $git->shouldNotReceive('isAvailable');
    $git->shouldNotReceive('isClean');
    $git->shouldNotReceive('head');
    $git->shouldNotReceive('commit');
    $git->shouldNotReceive('push');

    return $git;
}

function roRecordAt(string $path, array $data): object
{
    return new class($path, $data)
    {
        public function __construct(private string $path, public array $data) {}

        public function data()
        {
            return collect($this->data);
        }

        public function blueprint()
        {
            return new class
            {
                public function fields()
                {
                    return new class
                    {
                        public function all()
                        {
                            return collect();
                        }
                    };
                }
            };
        }

        public function get(string $key)
        {
            return $this->data[$key] ?? null;
        }

        public function set(string $key, $value): self
        {
            $this->data[$key] = $value;

            return $this;
        }

        public function remove(string $key): self
        {
            unset($this->data[$key]);

            return $this;
        }

        public function save(): bool
        {
            return true;
        }

        public function path(): string
        {
            return $this->path;
        }

        public function id(): string
        {
            return 'entry-1';
        }

        public function collectionHandle(): string
        {
            return 'pages';
        }
    };
}

function roDatabaseEntry(): object
{
    return roRecordAt(base_path('tests/tmp/readonly/content/collections/pages/about.md'), ['seo_description' => 'About us.']);
}

function roEntryOnDisk(): object
{
    $path = base_path('tests/tmp/readonly/about.md');
    File::put($path, "---\ntitle: About\n---\n");

    return roRecordAt($path, ['seo_description' => 'About us.']);
}

function roDescriptionApplier(GitRepository $git, object $entry): ContentApplier
{
    $content = Mockery::mock(ContentResolver::class);
    $content->shouldReceive('find')->andReturn($entry);

    return new ContentApplier(new FieldResolver(new ValueResolver), new ValueResolver, $content, $git, new CollectionSchema);
}

function roNewDescription(): ChangeRequest
{
    return new ChangeRequest(
        id: 'abc',
        check: 'meta_description.too_short',
        url: 'https://example.com/about',
        target: [],
        currentValue: 'About us.',
        suggestedValue: 'About us, what we do and who we do it for.',
    );
}

it('saves an entry held in the database without asking git anything', function () {
    $entry = roDatabaseEntry();

    $result = roDescriptionApplier(roGitThatMustNotBeAsked(enabled: true), $entry)->apply(roNewDescription(), dryRun: false)->toArray();

    expect($result['status'])->toBe('applied')
        ->and($result['location'])->not->toHaveKeys(['file', 'commit'])
        ->and($entry->get('seo_description'))->toBe('About us, what we do and who we do it for.');
});

it('does not skip a database entry because the site is not a git working tree', function () {
    $git = Mockery::mock(GitRepository::class)->makePartial();
    $git->shouldReceive('enabled')->andReturn(true);
    $git->shouldReceive('isAvailable')->andReturn(false);

    $result = roDescriptionApplier($git, roDatabaseEntry())->apply(roNewDescription(), dryRun: false)->toArray();

    expect($result['status'])->toBe('applied');
});

it('previews a database entry change cleanly too', function () {
    $result = roDescriptionApplier(roGitThatMustNotBeAsked(enabled: true), roDatabaseEntry())->apply(roNewDescription(), dryRun: true)->toArray();

    expect($result['status'])->toBe('applied');
});

it('saves a file entry without committing anything when git is off', function () {
    $entry = roEntryOnDisk();

    $result = roDescriptionApplier(roGitThatMustNotBeAsked(enabled: false), $entry)->apply(roNewDescription(), dryRun: false)->toArray();

    expect($result['status'])->toBe('applied')
        ->and($result['location'])->not->toHaveKeys(['file', 'commit'])
        ->and($entry->get('seo_description'))->toBe('About us, what we do and who we do it for.');
});

it('still reports a file entry as a git problem when git is on and the site has no working tree', function () {
    $git = Mockery::mock(GitRepository::class)->makePartial();
    $git->shouldReceive('enabled')->andReturn(true);
    $git->shouldReceive('isAvailable')->andReturn(false);

    $result = roDescriptionApplier($git, roEntryOnDisk())->apply(roNewDescription(), dryRun: false)->toArray();

    expect($result['status'])->toBe('skipped')
        ->and($result['reason'])->toBe('git_unavailable');
});

function roLinkApplierFor(GitRepository $git, object $entry): LinkApplier
{
    $content = Mockery::mock(ContentResolver::class);
    $content->shouldReceive('find')->andReturn($entry);

    return new LinkApplier($content, new MentionLinker, $git);
}

function roLinkChange(): ChangeRequest
{
    return new ChangeRequest(
        id: 'link-1',
        check: 'link.opportunity',
        url: 'https://example.com/about',
        target: ['anchor' => 'restrictive covenant clause', 'href' => '/insights/clause'],
        currentValue: 'restrictive covenant clause',
        suggestedValue: '[restrictive covenant clause](/insights/clause)',
    );
}

function roLinkableEntry(string $path): object
{
    return new class($path)
    {
        public array $data = ['content' => 'We explain the restrictive covenant clause in full.'];

        public function __construct(private string $path) {}

        public function data()
        {
            return collect($this->data);
        }

        public function blueprint()
        {
            $field = new Field('content', ['type' => 'markdown']);

            return new class($field)
            {
                public function __construct(private Field $field) {}

                public function fields()
                {
                    return new class($this->field)
                    {
                        public function __construct(private Field $field) {}

                        public function all()
                        {
                            return collect(['content' => $this->field]);
                        }
                    };
                }
            };
        }

        public function set(string $key, $value): self
        {
            $this->data[$key] = $value;

            return $this;
        }

        public function save(): bool
        {
            return true;
        }

        public function path(): string
        {
            return $this->path;
        }

        public function id(): string
        {
            return 'entry-1';
        }

        public function collectionHandle(): string
        {
            return 'pages';
        }
    };
}

it('links a database entry without asking git anything', function () {
    $entry = roLinkableEntry(base_path('tests/tmp/readonly/content/collections/pages/about.md'));

    $result = roLinkApplierFor(roGitThatMustNotBeAsked(enabled: true), $entry)->apply(roLinkChange(), dryRun: false)->toArray();

    expect($result['status'])->toBe('applied')
        ->and($result['location'])->not->toHaveKeys(['file', 'commit'])
        ->and($entry->data['content'])->toContain('[restrictive covenant clause](/insights/clause)');
});

it('links a file entry without committing when git is off', function () {
    $path = base_path('tests/tmp/readonly/about.md');
    File::put($path, 'x');

    $result = roLinkApplierFor(roGitThatMustNotBeAsked(enabled: false), roLinkableEntry($path))->apply(roLinkChange(), dryRun: false)->toArray();

    expect($result['status'])->toBe('applied');
});

function roAssetBlueprint(): object
{
    $blueprint = Mockery::mock();
    $blueprint->shouldReceive('fields->all->keys->all')->andReturn(['alt']);

    return $blueprint;
}

function roAssetOf(string $class, string $metaPath): Mockery\MockInterface
{
    $asset = Mockery::mock($class);
    $asset->shouldReceive('blueprint')->andReturn(roAssetBlueprint());
    $asset->shouldReceive('id')->andReturn('assets::hero.jpg');
    $asset->shouldReceive('get')->with('alt')->andReturn(null);
    $asset->shouldReceive('metaPath')->andReturn('.meta/hero.jpg.yaml');
    $asset->shouldReceive('container->disk->filesystem->path')->andReturn($metaPath);

    $assets = Mockery::mock();
    $assets->shouldReceive('findByUrl')->andReturn($asset);
    Asset::swap($assets);

    return $asset;
}

function roAltChange(): ChangeRequest
{
    return new ChangeRequest(
        id: 'alt-1',
        check: 'image.alt_missing',
        url: 'https://example.com/',
        target: ['match' => '/assets/hero.jpg'],
        currentValue: null,
        suggestedValue: 'A hero image.',
    );
}

it('saves alt text on a database asset without asking git anything', function () {
    $asset = roAssetOf(Statamic\Eloquent\Assets\Asset::class, base_path('tests/tmp/readonly/assets/.meta/hero.jpg.yaml'));
    $asset->shouldReceive('set')->once()->with('alt', 'A hero image.')->andReturnSelf();
    $asset->shouldReceive('save')->once();

    $applier = new AssetApplier(roGitThatMustNotBeAsked(enabled: true), Mockery::mock(TemplateApplier::class));
    $result = $applier->apply(roAltChange(), dryRun: false)->toArray();

    expect($result['status'])->toBe('applied')
        ->and($result['location'])->not->toHaveKeys(['file', 'commit']);
});

it('saves alt text on a file asset without committing when git is off', function () {
    $asset = roAssetOf(Statamic\Assets\Asset::class, base_path('tests/tmp/readonly/assets/.meta/hero.jpg.yaml'));
    $asset->shouldReceive('set')->once()->andReturnSelf();
    $asset->shouldReceive('save')->once();

    $applier = new AssetApplier(roGitThatMustNotBeAsked(enabled: false), Mockery::mock(TemplateApplier::class));

    expect($applier->apply(roAltChange(), dryRun: false)->toArray()['status'])->toBe('applied');
});

it('still commits alt text on a file asset whose meta file is yet to be written', function () {
    $asset = roAssetOf(Statamic\Assets\Asset::class, base_path('tests/tmp/readonly/assets/.meta/hero.jpg.yaml'));
    $asset->shouldReceive('set')->once()->andReturnSelf();
    $asset->shouldReceive('save')->once();

    $git = Mockery::mock(GitRepository::class);
    $git->shouldReceive('enabled')->andReturn(true);
    $git->shouldReceive('isAvailable')->andReturn(true);
    $git->shouldReceive('isClean')->andReturn(true, false);
    $git->shouldReceive('head')->andReturn('before');
    $git->shouldReceive('commit')->once()->andReturn('abc1234');
    $git->shouldReceive('push')->andReturn(true);

    $applier = new AssetApplier($git, Mockery::mock(TemplateApplier::class));
    $result = $applier->apply(roAltChange(), dryRun: false)->toArray();

    expect($result['location']['file'])->toBe('tests/tmp/readonly/assets/.meta/hero.jpg.yaml')
        ->and($result['location']['commit'])->toBe('abc1234');
});

it('only names a record file that is really on disk', function () {
    $present = roEntryOnDisk();

    expect(RecordFile::relative($present))->toBe('tests/tmp/readonly/about.md')
        ->and(RecordFile::relative(roDatabaseEntry()))->toBeNull()
        ->and(RecordFile::relative(roRecordAt('/somewhere/else/about.md', [])))->toBeNull()
        ->and(RecordFile::relative(new stdClass))->toBeNull();
});
