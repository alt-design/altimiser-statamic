<?php

namespace AltDesign\Altimiser\Drafts;

use Illuminate\Support\Str;

/**
 * Where a draft's body goes in a blueprint, and in what shape.
 *
 * Blueprints differ from site to site, so this looks for the field an editor
 * would write the page in: a Bard field, then a Markdown field, then a text set
 * in a page builder, then a plain textarea that is plainly the body. It never
 * writes to the title, the slug or the SEO fields, and where nothing fits it
 * says so rather than inventing a field the blueprint does not have.
 *
 * Images go directly under the heading they belong to, in whatever form the
 * field can hold: an image node in a Bard field with an image button, a
 * Markdown image in a Markdown field, and otherwise a marker naming the file,
 * for the editor to place by hand.
 *
 * Kept free of Statamic so the choice can be tested with plain arrays. Bard's
 * own format comes from a converter passed in, because only Statamic knows how
 * a given Bard field is configured.
 */
class BodyField
{
    /** @var array<int, string> */
    private array $textual = ['bard', 'markdown'];

    /** @var array<int, string> */
    private array $likelyNames = ['content', 'body', 'text', 'copy', 'article', 'rich_text', 'wysiwyg', 'article_body'];

    private bool $marked = false;

    /**
     * @param  array<string, array{type: string, images?: bool, sets?: array<string, array<string, string>>, image_fields?: array<string, array<int, string>>}>  $fields  handle to type, with each replicator set's fields, and which Bard fields have an image button
     * @param  callable(string $html, string $field, ?string $set): array<int, mixed>  $bard  HTML to Bard nodes
     * @param  string  $rowId  the key a page builder row is identified by, which a site can change
     * @param  array<int, array{place: string, src: string, url: string, alt: string, filename: string}>  $images  each under the heading named by place, with src as Bard stores it and url as a page links to it
     * @return ?array<string, mixed> the body as entry data, or null where nothing fits
     */
    public function place(array $fields, string $markdown, callable $bard, string $rowId = 'id', array $images = []): ?array
    {
        $fields = array_filter($fields, fn (array $field, string $handle): bool => ! $this->reserved($handle), ARRAY_FILTER_USE_BOTH);
        $this->marked = false;

        foreach ($this->textual as $type) {
            $handle = $this->preferred(array_keys(array_filter($fields, fn (array $field): bool => $field['type'] === $type)));

            if ($handle !== null) {
                $body = $this->withImages($markdown, $images, $this->form($type, $fields[$handle]['images'] ?? false));

                return [$handle => $this->value($type, $body, fn (string $html): array => $bard($html, $handle, null))];
            }
        }

        foreach ($fields as $handle => $field) {
            if ($field['type'] !== 'replicator') {
                continue;
            }

            $set = $this->preferred(array_keys(array_filter($field['sets'] ?? [], fn (array $setFields): bool => array_intersect($setFields, $this->textual) !== [])));

            if ($set === null) {
                continue;
            }

            $setFields = $field['sets'][$set];
            $type = in_array('bard', $setFields, true) ? 'bard' : 'markdown';
            $inner = $this->preferred(array_keys(array_filter($setFields, fn (string $setType): bool => $setType === $type)));
            $body = $this->withImages($markdown, $images, $this->form($type, in_array($inner, $field['image_fields'][$set] ?? [], true)));

            return [$handle => [[
                $rowId => Str::random(8),
                'type' => $set,
                'enabled' => true,
                $inner => $this->value($type, $body, fn (string $html): array => $bard($html, $inner, $set)),
            ]]];
        }

        $textarea = $this->preferred(array_keys(array_filter(
            $fields,
            fn (array $field, string $handle): bool => $field['type'] === 'textarea' && in_array($handle, $this->likelyNames, true),
            ARRAY_FILTER_USE_BOTH,
        )));

        return $textarea === null ? null : [$textarea => $this->withImages($markdown, $images, 'marker')];
    }

    /** Whether the last body placed had images it could only mark, for the editor to place. */
    public function marked(): bool
    {
        return $this->marked;
    }

    private function value(string $type, string $markdown, callable $bard): mixed
    {
        return $type === 'bard' ? $bard(Str::markdown($markdown, ['html_input' => 'strip', 'allow_unsafe_links' => false])) : $markdown;
    }

    private function form(string $type, bool $bardTakesImages): string
    {
        return match (true) {
            $type === 'markdown' => 'markdown',
            $bardTakesImages => 'bard',
            default => 'marker',
        };
    }

    /**
     * The draft with each image on a line of its own under its heading, or at
     * the end where the heading is not there.
     *
     * @param  array<int, array{place: string, src: string, url: string, alt: string, filename: string}>  $images
     */
    private function withImages(string $markdown, array $images, string $form): string
    {
        foreach ($images as $image) {
            $line = match ($form) {
                'bard' => '!['.$this->escaped($image['alt'])."](<{$image['src']}>)",
                'markdown' => '!['.$this->escaped($image['alt'])."](<{$image['url']}>)",
                default => "[IMAGE: {$image['filename']}]",
            };

            $this->marked = $this->marked || $form === 'marker';
            $heading = '/^(##[ \t]+'.preg_quote(trim($image['place']), '/').'[ \t#]*)$/mi';
            $placed = preg_replace($heading, "$1\n\n".addcslashes($line, '\\$'), $markdown, 1, $count);

            $markdown = $count === 1 ? (string) $placed : rtrim($markdown)."\n\n{$line}";
        }

        return $markdown;
    }

    private function escaped(string $alt): string
    {
        return addcslashes(str_replace(["\r", "\n"], ' ', $alt), '\\[]');
    }

    /**
     * The handle most likely to be the body: one with a body-like name, else
     * the first.
     *
     * @param  array<int, string>  $handles
     */
    private function preferred(array $handles): ?string
    {
        foreach ($this->likelyNames as $name) {
            if (in_array($name, $handles, true)) {
                return $name;
            }
        }

        return $handles[0] ?? null;
    }

    private function reserved(string $handle): bool
    {
        return in_array($handle, ['title', 'slug'], true) || str_starts_with($handle, 'alt_seo_');
    }
}
