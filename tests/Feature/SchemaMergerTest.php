<?php

use AltDesign\Altimiser\Applying\CannotMergeMarkup;
use AltDesign\Altimiser\Applying\SchemaMerger;

function merged(string $stored, array $additions, string $type = 'NewsArticle', ?string $id = null): string
{
    return (new SchemaMerger)->merge($stored, $type, $id, json_encode($additions));
}

function refusal(callable $merge): ?string
{
    try {
        $merge();
    } catch (CannotMergeMarkup $exception) {
        return $exception->reason;
    }

    return null;
}

it('adds the missing properties and leaves the variables already there alone', function () {
    $stored = <<<'JSON'
    {
        "@type": "NewsArticle",
        "headline": "{{ title }}",
        "datePublished": "{{ date | format('Y-m-d') }}",
        "url": "https://example.com/news/{{ slug }}"
    }
    JSON;

    $block = merged($stored, ['image' => '{{ feature_image:permalink }}', 'author' => ['@type' => 'Organization', 'name' => 'Adams & Moore']]);

    expect(json_decode($block, true))->toBe([
        '@type' => 'NewsArticle',
        'headline' => '{{ title }}',
        'datePublished' => "{{ date | format('Y-m-d') }}",
        'url' => 'https://example.com/news/{{ slug }}',
        'image' => '{{ feature_image:permalink }}',
        'author' => ['@type' => 'Organization', 'name' => 'Adams & Moore'],
    ])
        ->and($block)->toContain("\n")
        ->and($block)->toContain('https://example.com/news/{{ slug }}')
        ->and($block)->toContain('Adams & Moore');
});

it('keeps markup written on one line on one line', function () {
    expect(merged('{ "@type": "NewsArticle", "headline": "{{ title }}" }', ['image' => 'https://example.com/a.jpg']))
        ->toBe('{"@type":"NewsArticle","headline":"{{ title }}","image":"https://example.com/a.jpg"}');
});

it('keeps the indentation the markup was written with, so the commit shows only what was added', function (string $indent) {
    $stored = "{\n{$indent}\"@type\": \"NewsArticle\",\n{$indent}\"about\": {\n{$indent}{$indent}\"name\": \"x\"\n{$indent}}\n}";

    expect(merged($stored, ['image' => 'z']))
        ->toBe("{\n{$indent}\"@type\": \"NewsArticle\",\n{$indent}\"about\": {\n{$indent}{$indent}\"name\": \"x\"\n{$indent}},\n{$indent}\"image\": \"z\"\n}");
})->with(['two spaces' => '  ', 'four spaces' => '    ', 'a tab' => "\t"]);

it('finds the node inside a graph or another node', function () {
    $stored = '{"@graph":[{"@type":"WebPage","mainEntity":{"@type":"https://schema.org/NewsArticle","headline":"x"}},{"@type":"Person","name":"y"}]}';

    expect(json_decode(merged($stored, ['image' => 'z']), true)['@graph'][0]['mainEntity']['image'])->toBe('z');
});

it('keeps an empty object an object', function () {
    expect(merged('{"@type":"NewsArticle","about":{},"keywords":[]}', ['image' => 'z']))
        ->toBe('{"@type":"NewsArticle","about":{},"keywords":[],"image":"z"}');
});

it('adds inside a property that is already there without touching the rest of it', function () {
    $stored = '{"@type":"Product","offers":{"@type":"Offer","price":"{{ price }}"}}';

    expect(json_decode(merged($stored, ['offers' => ['availability' => 'https://schema.org/InStock']], 'Product'), true)['offers'])
        ->toBe(['@type' => 'Offer', 'price' => '{{ price }}', 'availability' => 'https://schema.org/InStock']);
});

it('fills a property left blank', function () {
    expect(json_decode(merged('{"@type":"NewsArticle","image":""}', ['image' => 'z']), true)['image'])->toBe('z');
});

it('returns the block untouched when everything is already there', function () {
    $stored = "{ \"@type\": \"NewsArticle\",\n \"image\": \"z\" }";

    expect(merged($stored, ['image' => 'z']))->toBe($stored);
});

it('never replaces a value somebody already set', function () {
    expect(refusal(fn () => merged('{"@type":"NewsArticle","image":"{{ hero:url }}"}', ['image' => 'z'])))->toBe('value_present')
        ->and(refusal(fn () => merged('{"@type":"Product","offers":[{"price":1}]}', ['offers' => ['availability' => 'x']], 'Product')))->toBe('value_present');
});

it('adds nothing at all when one of the properties is already set to something else', function () {
    expect(refusal(fn () => merged('{"@type":"NewsArticle","image":"{{ hero:url }}"}', ['author' => ['name' => 'a'], 'image' => 'z'])))->toBe('value_present');
});

it('refuses markup that has no such node, because it is built somewhere else', function () {
    expect(refusal(fn () => merged('{"@type":"WebPage"}', ['image' => 'z'])))->toBe('markup_elsewhere');
});

it('refuses to choose between two nodes of the type', function () {
    expect(refusal(fn () => merged('[{"@type":"NewsArticle"},{"@type":"NewsArticle"}]', ['image' => 'z'])))->toBe('ambiguous');
});

it('uses the identity to tell two nodes of the type apart', function () {
    $stored = '[{"@type":"Organization","@id":"#firm"},{"@type":"Organization","@id":"#insurer"}]';

    expect(merged($stored, ['logo' => 'z'], 'Organization', '#firm'))
        ->toBe('[{"@type":"Organization","@id":"#firm","logo":"z"},{"@type":"Organization","@id":"#insurer"}]');
});

it('does not add to a node identified as something else', function () {
    expect(refusal(fn () => merged('{"@type":"Organization","@id":"#insurer"}', ['logo' => 'z'], 'Organization', '#firm')))->toBe('markup_elsewhere');
});

it('takes a node whose identity is a variable, or that has none, where it is the only one', function () {
    expect(json_decode(merged('{"@type":"Organization","@id":"{{ site:url }}#firm"}', ['logo' => 'z'], 'Organization', 'https://example.com#firm'), true)['logo'])->toBe('z')
        ->and(json_decode(merged('{"@type":"Organization"}', ['logo' => 'z'], 'Organization', '#firm'), true)['logo'])->toBe('z');
});

it('refuses markup with a loop or a conditional in it, which is not JSON until it runs', function () {
    expect(refusal(fn () => merged('{"@type":"NewsArticle","a":[{{ collection:news }}{"b":1}{{ /collection:news }}]}', ['image' => 'z'])))->toBe('markup_not_json');
});

it('refuses additions that are not an object', function () {
    expect(refusal(fn () => (new SchemaMerger)->merge('{"@type":"NewsArticle"}', 'NewsArticle', null, '["a"]')))->toBe('bad_suggestion')
        ->and(refusal(fn () => (new SchemaMerger)->merge('{"@type":"NewsArticle"}', 'NewsArticle', null, 'nope')))->toBe('bad_suggestion')
        ->and(refusal(fn () => (new SchemaMerger)->merge('{"@type":"NewsArticle"}', 'NewsArticle', null, '{}')))->toBe('bad_suggestion');
});
