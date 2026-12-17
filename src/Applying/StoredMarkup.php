<?php

namespace AltDesign\Altimiser\Applying;

/**
 * The block of structured data a page renders, and where it is kept.
 *
 * Alt SEO reads it from the page, which takes it from the entry's own field or,
 * where that is empty, from the values its collection injects. A default in the
 * blueprint is neither, and belongs to whoever looks after the site's code.
 */
class StoredMarkup
{
    private static string $field = 'alt_seo_schema';

    private function __construct(
        private object $entry,
        private ?object $collection,
        private CollectionSchema $collections,
        private mixed $stored,
    ) {}

    /** The markup this page uses, or null where none is kept in its content. */
    public static function for(object $entry, CollectionSchema $collections): ?self
    {
        $own = $entry->get(self::$field);

        if (self::textIn($own) !== null) {
            return new self($entry, null, $collections, $own);
        }

        if (self::isInherited($entry)) {
            return null;
        }

        $collection = method_exists($entry, 'collection') ? $entry->collection() : null;
        $injected = is_object($collection) ? $collection->cascade(self::$field) : null;

        return self::textIn($injected) === null ? null : new self($entry, $collection, $collections, $injected);
    }

    /** Whether a translation takes its markup from the entry it was made from, ahead of anything its collection injects. */
    private static function isInherited(object $entry): bool
    {
        $origin = method_exists($entry, 'origin') ? $entry->origin() : null;

        return $origin !== null && (self::textIn($origin->get(self::$field)) !== null || self::isInherited($origin));
    }

    /**
     * The published entries whose pages change with this markup, where it is the collection's.
     *
     * @return array<int, object>
     */
    public function sharedBy(): array
    {
        if ($this->collection === null) {
            return [];
        }

        return $this->collection->queryEntries()->where('published', true)->get()
            ->filter(fn (object $entry): bool => self::for($entry, $this->collections)?->collection !== null)
            ->all();
    }

    public function text(): string
    {
        return (string) self::textIn($this->stored);
    }

    /** The file it is kept in, or null on a site holding its content in a database. */
    public function file(): ?string
    {
        return $this->collection === null ? RecordFile::relative($this->entry) : $this->collections->path($this->collection);
    }

    /** Whether saving it would rewrite a collection file somebody has laid out by hand. */
    public function isKeptByHand(): bool
    {
        return $this->collection !== null && ! $this->collections->canonical($this->collection);
    }

    /** @return array<string, mixed> */
    public function location(): array
    {
        return match (true) {
            $this->collection !== null => ['type' => 'collection', 'collection' => $this->entry->collectionHandle()],
            method_exists($this->entry, 'taxonomyHandle') => ['type' => 'term', 'id' => $this->entry->id(), 'taxonomy' => $this->entry->taxonomyHandle()],
            default => ['type' => 'entry', 'id' => $this->entry->id(), 'collection' => $this->entry->collectionHandle()],
        } + ['field' => self::$field];
    }

    public function write(string $block): void
    {
        $this->save(is_array($this->stored) ? [...$this->stored, 'code' => $block] : $block);
    }

    public function restore(): void
    {
        $this->save($this->stored);
    }

    private function save(mixed $value): void
    {
        if ($this->collection === null) {
            $this->entry->set(self::$field, $value)->save();

            return;
        }

        $this->collections->restore($this->collection, [...$this->collections->injected($this->collection), self::$field => $value]);
    }

    /** A code field stores its text beside the language it is written in. */
    private static function textIn(mixed $stored): ?string
    {
        $text = is_array($stored) ? ($stored['code'] ?? null) : $stored;

        return is_string($text) && trim($text) !== '' ? $text : null;
    }
}
