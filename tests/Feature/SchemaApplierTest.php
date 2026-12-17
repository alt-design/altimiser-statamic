<?php

use AltDesign\Altimiser\Applying\ChangeRequest;
use AltDesign\Altimiser\Applying\CollectionSchema;
use AltDesign\Altimiser\Applying\ContentResolver;
use AltDesign\Altimiser\Applying\GitRepository;
use AltDesign\Altimiser\Applying\MarkupRenderer;
use AltDesign\Altimiser\Applying\SchemaApplier;
use AltDesign\Altimiser\Applying\SchemaMerger;
use AltDesign\Altimiser\Http\Controllers\ChangesController;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** A collection as far as this touches it: its inject. */
function injecting(array $inject = []): object
{
    return new class($inject)
    {
        public int $saves = 0;

        /** @var array<int, object> */
        public array $entries = [];

        public function __construct(public array $inject) {}

        public function queryEntries(): object
        {
            return new class($this->entries)
            {
                public function __construct(private array $entries) {}

                public function where(string $column, mixed $value): self
                {
                    return $this;
                }

                public function get(): Collection
                {
                    return collect($this->entries);
                }
            };
        }

        public function handle(): string
        {
            return 'news';
        }

        public function cascade($key = null)
        {
            if (is_array($key)) {
                $this->inject = $key;

                return $this;
            }

            return $key === null ? collect($this->inject) : ($this->inject[$key] ?? null);
        }

        public function save(): bool
        {
            $this->saves++;

            return true;
        }
    };
}

function article(array $data = [], ?object $collection = null): object
{
    return new class($data, $collection ?? injecting())
    {
        public int $saves = 0;

        public function __construct(public array $data, private object $collection) {}

        public function get(string $key): mixed
        {
            return $this->data[$key] ?? null;
        }

        public function origin(): ?object
        {
            return $this->data['origin'] ?? null;
        }

        public function set(string $key, mixed $value): self
        {
            $this->data[$key] = $value;

            return $this;
        }

        public function save(): bool
        {
            $this->saves++;

            return true;
        }

        public function id(): string
        {
            return 'entry-1';
        }

        public function collectionHandle(): string
        {
            return 'news';
        }

        public function collection(): object
        {
            return $this->collection;
        }
    };
}

/** @param array<string, string> $values what each variable renders to on this page */
function schemaApplier(?object $entry, array $values = [], ?GitRepository $git = null): SchemaApplier
{
    $content = Mockery::mock(ContentResolver::class);
    $content->shouldReceive('find')->andReturn($entry);
    $content->shouldReceive('findTerm')->andReturn(null);

    $renderer = Mockery::mock(MarkupRenderer::class);
    $renderer->shouldReceive('render')->andReturnUsing(fn (string $markup): mixed => json_decode(strtr($markup, $values)));

    if ($git === null) {
        $git = Mockery::mock(GitRepository::class);
        $git->shouldReceive('enabled')->andReturn(false);
    }

    return new SchemaApplier($content, new SchemaMerger, $renderer, new CollectionSchema, $git);
}

function completing(array $additions, array $overrides = []): ChangeRequest
{
    return ChangeRequest::fromArray([
        'id' => 'abc',
        'check' => 'rich_result.article',
        'url' => 'https://example.com/news/a',
        'target' => ['node' => ['type' => 'NewsArticle', 'id' => null]],
        'suggested_value' => json_encode($additions),
        ...$overrides,
    ]);
}

it('supports the checks listed for it', function () {
    $applier = schemaApplier(null);

    expect($applier->supports('rich_result.article'))->toBeTrue()
        ->and($applier->supports('rich_result.organisation'))->toBeTrue()
        ->and($applier->supports('rich_result.breadcrumb'))->toBeFalse()
        ->and($applier->supports('structured_data.missing'))->toBeFalse();
});

it('adds to the markup in the page\'s own field and reports the block before and after', function () {
    $entry = article(['alt_seo_schema' => '{"@type":"NewsArticle","headline":"{{ title }}"}']);

    $result = schemaApplier($entry)->apply(completing(['image' => 'https://example.com/a.jpg']), dryRun: false)->toArray();

    $after = '{"@type":"NewsArticle","headline":"{{ title }}","image":"https://example.com/a.jpg"}';

    expect($result['status'])->toBe('applied')
        ->and($result['from'])->toBe('{"@type":"NewsArticle","headline":"{{ title }}"}')
        ->and($result['to'])->toBe($after)
        ->and($result['location'])->toMatchArray(['type' => 'entry', 'id' => 'entry-1', 'field' => 'alt_seo_schema'])
        ->and($entry->data['alt_seo_schema'])->toBe($after)
        ->and($entry->saves)->toBe(1);
});

it('is reached by a change sent to the receiver', function () {
    $entry = article(['alt_seo_schema' => '{"@type":"NewsArticle"}']);
    app()->instance(SchemaApplier::class, schemaApplier($entry));

    $response = app(ChangesController::class)(new Request(['changes' => [[
        'id' => 'abc',
        'check' => 'rich_result.article',
        'url' => 'https://example.com/news/a',
        'target' => ['selector' => 'script', 'attribute' => null, 'node' => ['type' => 'NewsArticle', 'id' => null], 'missing' => ['image']],
        'current_value' => null,
        'suggested_value' => '{"image":"https://example.com/a.jpg"}',
    ]]]));

    expect($response->getData(true)['results'][0]['status'])->toBe('applied')
        ->and($entry->data['alt_seo_schema'])->toBe('{"@type":"NewsArticle","image":"https://example.com/a.jpg"}');
});

it('keeps the language a code field stores beside the markup', function () {
    $entry = article(['alt_seo_schema' => ['code' => '{"@type":"NewsArticle"}', 'mode' => 'javascript']]);

    schemaApplier($entry)->apply(completing(['image' => 'a']), dryRun: false);

    expect($entry->data['alt_seo_schema'])->toBe(['code' => '{"@type":"NewsArticle","image":"a"}', 'mode' => 'javascript']);
});

it('adds to the collection\'s markup where the page takes it from there', function () {
    $collection = injecting(['template' => 'news/show', 'alt_seo_schema' => '{"@type":"NewsArticle"}']);
    $entry = article([], $collection);

    $result = schemaApplier($entry)->apply(completing(['image' => 'a']), dryRun: false)->toArray();

    expect($result['status'])->toBe('applied')
        ->and($result['location'])->toMatchArray(['type' => 'collection', 'collection' => 'news', 'field' => 'alt_seo_schema'])
        ->and($collection->inject)->toBe(['template' => 'news/show', 'alt_seo_schema' => '{"@type":"NewsArticle","image":"a"}'])
        ->and($entry->saves)->toBe(0);

    expect(schemaApplier(article([], $collection))->apply(completing(['image' => 'a']), dryRun: false)->toArray()['status'])->toBe('already_applied')
        ->and($collection->saves)->toBe(1);
});

it('leaves markup that is not in content to a developer', function () {
    $result = schemaApplier(article())->apply(completing(['image' => 'a']), dryRun: false)->toArray();

    expect($result['status'])->toBe('skipped')
        ->and($result['reason'])->toBe('markup_elsewhere');
});

it('passes on why the markup could not be added to', function () {
    $entry = article(['alt_seo_schema' => '{"@type":"NewsArticle","image":"{{ hero:url }}"}']);

    $result = schemaApplier($entry)->apply(completing(['image' => 'a']), dryRun: false)->toArray();

    expect($result['reason'])->toBe('value_present')
        ->and($entry->saves)->toBe(0);
});

it('leaves out a value this page has nothing to fill it with, and adds the rest', function () {
    $entry = article(['alt_seo_schema' => '{"@type":"NewsArticle"}']);

    $result = schemaApplier($entry, ['{{ feature_image:permalink }}' => ''])
        ->apply(completing(['image' => '{{ feature_image:permalink }}', 'author' => ['name' => 'Firm']]), dryRun: false)->toArray();

    expect($result['status'])->toBe('applied')
        ->and($result['location']['left_out'])->toBe(['image'])
        ->and($entry->data['alt_seo_schema'])->toBe('{"@type":"NewsArticle","author":{"name":"Firm"}}');
});

it('says which values are empty where the page can fill none of them', function () {
    $entry = article(['alt_seo_schema' => '{"@type":"NewsArticle"}']);

    $result = schemaApplier($entry, ['{{ feature_image:permalink }}' => ''])
        ->apply(completing(['image' => ['url' => '{{ feature_image:permalink }}']]), dryRun: false)->toArray();

    expect($result['reason'])->toBe('nothing_to_add')
        ->and($result['message'])->toContain('image')
        ->and($entry->saves)->toBe(0);
});

it('writes nothing where a value would break the markup on this page', function () {
    $entry = article(['alt_seo_schema' => '{"@type":"NewsArticle"}']);

    $result = schemaApplier($entry, ['{{ strapline }}' => 'the "best" one'])
        ->apply(completing(['headline' => '{{ strapline }}']), dryRun: false)->toArray();

    expect($result['reason'])->toBe('breaks_markup')
        ->and($entry->saves)->toBe(0);
});

it('writes nothing on a dry run', function () {
    $entry = article(['alt_seo_schema' => '{"@type":"NewsArticle"}']);

    $result = schemaApplier($entry)->apply(completing(['image' => 'a']), dryRun: true)->toArray();

    expect($result['status'])->toBe('applied')
        ->and($result['to'])->toBe('{"@type":"NewsArticle","image":"a"}')
        ->and($entry->saves)->toBe(0);
});

it('puts the block back as it was on a revert', function () {
    $entry = article(['alt_seo_schema' => ['code' => '{"@type":"NewsArticle","image":"a"}', 'mode' => 'javascript']]);

    $result = schemaApplier($entry)->apply(completing([], [
        'current_value' => '{"@type":"NewsArticle","image":"a"}',
        'suggested_value' => '{ "@type": "NewsArticle" }',
        'revert' => true,
    ]), dryRun: false)->toArray();

    expect($result['status'])->toBe('applied')
        ->and($entry->data['alt_seo_schema'])->toBe(['code' => '{ "@type": "NewsArticle" }', 'mode' => 'javascript']);
});

it('refuses a revert once the markup has been edited since', function () {
    $entry = article(['alt_seo_schema' => '{"@type":"NewsArticle","image":"b"}']);

    $result = schemaApplier($entry)->apply(completing([], [
        'current_value' => '{"@type":"NewsArticle","image":"a"}',
        'suggested_value' => '{"@type":"NewsArticle"}',
        'revert' => true,
    ]), dryRun: false)->toArray();

    expect($result['reason'])->toBe('value_changed')
        ->and($entry->saves)->toBe(0);
});

it('needs a suggestion, a node to add it to and a page', function () {
    expect(schemaApplier(article())->apply(completing([], ['suggested_value' => null]), false)->toArray()['reason'])->toBe('no_suggestion')
        ->and(schemaApplier(article())->apply(completing(['image' => 'a'], ['target' => []]), false)->toArray()['reason'])->toBe('no_suggestion')
        ->and(schemaApplier(null)->apply(completing(['image' => 'a']), false)->toArray()['reason'])->toBe('not_found');
});

it('puts the markup back when the edit cannot be committed', function () {
    $file = 'tests/tmp/article.md';
    @mkdir(base_path('tests/tmp'), 0777, true);
    file_put_contents(base_path($file), 'x');

    $entry = new class
    {
        public mixed $schema = '{"@type":"NewsArticle"}';

        public function get(string $key): mixed
        {
            return $this->schema;
        }

        public function set(string $key, mixed $value): self
        {
            $this->schema = $value;

            return $this;
        }

        public function save(): bool
        {
            return true;
        }

        public function path(): string
        {
            return base_path('tests/tmp/article.md');
        }

        public function id(): string
        {
            return 'entry-1';
        }

        public function collectionHandle(): string
        {
            return 'news';
        }
    };

    $git = Mockery::mock(GitRepository::class);
    $git->shouldReceive('enabled')->andReturn(true);
    $git->shouldReceive('isAvailable')->andReturn(true);
    $git->shouldReceive('isClean')->andReturn(true, false);
    $git->shouldReceive('head')->andReturn('sha');
    $git->shouldReceive('commit')->andReturn(null);

    $result = schemaApplier($entry, [], $git)->apply(completing(['image' => 'a']), dryRun: false)->toArray();

    unlink(base_path($file));

    expect($result['status'])->toBe('failed')
        ->and($entry->schema)->toBe('{"@type":"NewsArticle"}');
});

it('leaves the collection\'s markup alone where the addition would break it on another page', function (array $other, string $status) {
    $collection = injecting(['alt_seo_schema' => '{"@type":"NewsArticle"}']);
    $entry = article([], $collection);
    $collection->entries = [$entry, article($other, $collection)];

    $renderer = Mockery::mock(MarkupRenderer::class);
    $renderer->shouldReceive('render')->andReturnUsing(fn (string $markup, object $page): mixed => $page === $entry ? json_decode($markup) : null);
    $content = Mockery::mock(ContentResolver::class);
    $content->shouldReceive('find')->andReturn($entry);
    $git = Mockery::mock(GitRepository::class);
    $git->shouldReceive('enabled')->andReturn(false);

    $result = (new SchemaApplier($content, new SchemaMerger, $renderer, new CollectionSchema, $git))
        ->apply(completing(['headline' => '{{ strapline }}']), dryRun: false)->toArray();

    expect($result['status'])->toBe($status)
        ->and($collection->saves)->toBe($status === 'applied' ? 1 : 0);
})->with([
    'a page using it' => [[], 'skipped'],
    'a page with markup of its own' => [['alt_seo_schema' => '{"@type":"Event"}'], 'applied'],
]);

it('leaves markup a translation takes from its original to a developer', function () {
    $collection = injecting(['alt_seo_schema' => '{"@type":"NewsArticle"}']);
    $entry = article(['origin' => article(['alt_seo_schema' => '{"@type":"NewsArticle"}'], $collection)], $collection);

    $result = schemaApplier($entry)->apply(completing(['image' => 'a']), dryRun: false)->toArray();

    expect($result['reason'])->toBe('markup_elsewhere')
        ->and($collection->saves)->toBe(0);
});
