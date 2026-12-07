<?php

namespace AltDesign\Altimiser\Drafts;

use AltDesign\Altimiser\Applying\ContentResolver;
use AltDesign\Altimiser\Applying\GitRepository;
use AltDesign\Altimiser\Applying\RecordFile;
use Illuminate\Support\Str;
use Statamic\Contracts\Assets\Asset;
use Statamic\Facades\Collection as Collections;
use Statamic\Facades\Entry as Entries;
use Statamic\Facades\Site;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Fields\Fields;
use Statamic\Fieldtypes\Bard\Augmentor;
use Statamic\Fieldtypes\RowId;

/**
 * A content draft from Altimiser, saved as an unpublished entry for an editor
 * to finish.
 *
 * Unpublished is the whole point. A draft is written by a model from the
 * business's answers and carries its gaps marked in the text, so it is only
 * ever somewhere for an editor to start, and nothing reaches the site until
 * somebody presses publish.
 *
 * The idea it came from is recorded on the entry, so sending the same idea
 * again rewrites its draft rather than adding a second one, but only while the
 * draft is still unpublished. Once somebody has published it, it is theirs.
 *
 * Its images arrive already in the asset library, named by their asset ids.
 * One with nowhere to go is still in the library, and the response says where.
 */
class DraftEntries
{
    public function __construct(
        private ContentResolver $resolver,
        private GitRepository $git,
        private BodyField $body,
        private DraftImages $images,
    ) {}

    /**
     * @param  array{reference: string, title: string, meta_description?: ?string, body: string, collection?: ?string, expands?: ?string, images?: array<int, array{asset: string, place: string, alt?: ?string}>}  $draft
     * @return array<string, mixed>
     */
    public function store(array $draft): array
    {
        $beside = filled($draft['expands'] ?? null) ? $this->resolver->find($this->path((string) $draft['expands'])) : null;

        if (filled($draft['expands'] ?? null) && $beside === null) {
            return $this->refused('page_not_found', "No entry lives at {$this->path((string) $draft['expands'])}, so there is nothing to put the draft beside.");
        }

        $collection = $beside?->collection() ?? Collections::findByHandle((string) ($draft['collection'] ?? ''));

        if ($collection === null) {
            return $this->refused('collection_not_found', 'There is no collection called "'.($draft['collection'] ?? '').'" on this site.');
        }

        $blueprint = $beside?->blueprint() ?? $collection->entryBlueprint();
        $entry = Entries::query()->where('collection', $collection->handle())->where('altimiser_idea', $draft['reference'])->first();

        if ($entry?->published()) {
            return $this->refused('already_published', "The draft for this idea was published as \"{$entry->get('title')}\", so it is left alone.");
        }

        $file = $entry === null ? null : $this->relativePath($entry);

        if ($file !== null && $this->git->enabled() && ! $this->git->isClean($file)) {
            return $this->refused('git_dirty', "{$file} has changes nobody has committed, which are somebody's work, so the draft was not rewritten over them.");
        }

        [$images, $notes] = $this->images->find($draft['images'] ?? []);
        $featured = collect($images)->firstWhere('place', 'featured');

        $inBody = $this->inBody($images);

        $body = $this->body->place(
            $this->describe($blueprint),
            $draft['body'],
            fn (string $html, string $field, ?string $set): array => $this->withAlt($this->bard($blueprint, $field, $set, $html), $inBody),
            app(RowId::class)->handle(),
            $inBody,
        );

        if ($body === null) {
            return $this->refused('no_body_field', "The {$blueprint->title()} blueprint has no Bard, Markdown or page builder text field to write the draft into.");
        }

        if ($this->body->marked()) {
            $notes[] = 'The body field cannot hold images, so each is marked in the text where it goes, for an editor to place from the asset library.';
        }

        $created = $entry === null;
        $entry ??= Entries::make()
            ->collection($collection->handle())
            ->blueprint($blueprint->handle())
            ->locale(Site::default()->handle())
            ->slug($this->slug($collection->handle(), $beside ? $beside->slug().'-draft' : Str::slug($draft['title'])));

        if ($created && $collection->dated()) {
            $entry->date(now()->startOfDay());
        }

        $entry->published(false)->set('title', $draft['title'])->set('altimiser_idea', $draft['reference']);

        foreach ($body as $field => $value) {
            $entry->set($field, $value);
        }

        $description = $this->descriptionField($blueprint);

        if ($description !== null && filled($draft['meta_description'] ?? null)) {
            $entry->set($description, $draft['meta_description']);
        }

        if ($featured !== null) {
            $notes[] = $this->images->feature($entry, $blueprint, $featured['asset']);
        }

        $entry->save();

        return [
            'status' => $created ? 'created' : 'updated',
            'id' => $entry->id(),
            'collection' => $collection->handle(),
            'edit_url' => $entry->editUrl(),
            ...$this->withNotes($this->commit($entry, $draft['title']), array_filter($notes)),
        ];
    }

    /**
     * The body's images as BodyField places them: src as Bard stores an asset,
     * url as a page links to it.
     *
     * @param  array<int, array{asset: Asset, place: string, alt: string}>  $images
     * @return array<int, array{place: string, src: string, url: string, alt: string, filename: string}>
     */
    private function inBody(array $images): array
    {
        return collect($images)
            ->reject(fn (array $image): bool => $image['place'] === 'featured')
            ->map(fn (array $image): array => [
                'place' => $image['place'],
                'src' => 'asset::'.$image['asset']->id(),
                'url' => (string) $image['asset']->url(),
                'alt' => $image['alt'],
                'filename' => $image['asset']->basename(),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $commit
     * @param  array<int, string>  $notes
     * @return array<string, mixed>
     */
    private function withNotes(array $commit, array $notes): array
    {
        $message = implode(' ', array_filter([...$notes, $commit['message'] ?? null]));

        return $message === '' ? $commit : [...$commit, 'message' => $message];
    }

    /**
     * Each field's type, and for a page builder the fields of every set, in the
     * plain shape BodyField chooses from.
     *
     * @return array<string, array{type: string, sets?: array<string, array<string, string>>}>
     */
    private function describe(Blueprint $blueprint): array
    {
        return $blueprint->fields()->all()
            ->map(fn (Field $field): array => array_filter([
                'type' => $field->type(),
                'images' => $this->takesImages($field),
                'sets' => $field->type() === 'replicator' ? collect($field->fieldtype()->flattenedSetsConfig())
                    ->map(fn (array $set): array => (new Fields($set['fields'] ?? []))->all()->map(fn (Field $inner): string => $inner->type())->all())
                    ->all() : null,
                'image_fields' => $field->type() === 'replicator' ? collect($field->fieldtype()->flattenedSetsConfig())
                    ->map(fn (array $set): array => (new Fields($set['fields'] ?? []))->all()->filter(fn (Field $inner): bool => $this->takesImages($inner))->keys()->all())
                    ->all() : null,
            ]))
            ->all();
    }

    /** A Bard field whose editor has an image button, which only works with a container to choose from. */
    private function takesImages(Field $field): bool
    {
        if ($field->type() !== 'bard') {
            return false;
        }

        return filled($field->fieldtype()->config('container')) && in_array('image', (array) $field->fieldtype()->config('buttons'), true);
    }

    /**
     * HTML as the nodes a Bard field stores, converted by that field's own
     * configuration so the result is what an editor typing it would produce.
     *
     * @return array<int, mixed>
     */
    private function bard(Blueprint $blueprint, string $handle, ?string $set, string $html): array
    {
        $field = $set === null ? $blueprint->field($handle) : $this->fieldInSet($blueprint, $set, $handle);

        return (new Augmentor($field->fieldtype()))->renderHtmlToProsemirror($html)['content'] ?? [];
    }

    /**
     * Puts each image's alt text on its node, which the conversion from HTML
     * drops because the node's parser reads only the address.
     *
     * @param  array<int, mixed>  $nodes
     * @param  array<int, array{src: string, alt: string}>  $images
     * @return array<int, mixed>
     */
    private function withAlt(array $nodes, array $images): array
    {
        $alts = array_column($images, 'alt', 'src');

        return array_map(function (mixed $node) use ($alts, $images): mixed {
            if (! is_array($node)) {
                return $node;
            }

            if (($node['type'] ?? null) === 'image') {
                $alt = $alts[(string) ($node['attrs']['src'] ?? '')] ?? null;

                if (filled($alt)) {
                    $node['attrs']['alt'] = $alt;
                }
            }

            if (is_array($node['content'] ?? null)) {
                $node['content'] = $this->withAlt($node['content'], $images);
            }

            return $node;
        }, $nodes);
    }

    private function fieldInSet(Blueprint $blueprint, string $set, string $handle): ?Field
    {
        foreach ($blueprint->fields()->all() as $field) {
            $sets = $field->type() === 'replicator' ? $field->fieldtype()->flattenedSetsConfig() : [];

            if (isset($sets[$set])) {
                return (new Fields($sets[$set]['fields'] ?? []))->get($handle);
            }
        }

        return null;
    }

    /** The first of the configured meta description fields that this blueprint has. */
    private function descriptionField(Blueprint $blueprint): ?string
    {
        foreach ((array) config('altimiser.fields.meta_description', []) as $handle) {
            if ($blueprint->hasField($handle)) {
                return $handle;
            }
        }

        return null;
    }

    private function slug(string $collection, string $wanted): string
    {
        $slug = $wanted;

        for ($suffix = 2; Entries::query()->where('collection', $collection)->where('slug', $slug)->exists(); $suffix++) {
            $slug = "{$wanted}-{$suffix}";
        }

        return $slug;
    }

    /**
     * Commits the entry's file where nothing else has, so a site that deploys
     * from its repository keeps the draft. A database-driven site has no file,
     * and a site that is not a git checkout has nothing to commit it to; an
     * unpublished draft is harmless on either.
     *
     * @return array<string, mixed>
     */
    private function commit(object $entry, string $title): array
    {
        $file = $this->relativePath($entry);

        if ($file === null || ! $this->git->enabled() || ! $this->git->isAvailable() || $this->git->isClean($file)) {
            return [];
        }

        $commit = $this->git->commit($file, '[BOT] Altimiser: draft of '.Str::limit($title, 80));

        return $commit === null
            ? ['commit' => null, 'message' => "{$file} was saved but could not be committed. It needs committing by hand."]
            : ['file' => $file, 'commit' => $commit, 'pushed' => $this->git->push()];
    }

    private function relativePath(object $entry): ?string
    {
        return RecordFile::relative($entry);
    }

    private function path(string $url): string
    {
        return '/'.trim((string) (parse_url($url, PHP_URL_PATH) ?: ''), '/');
    }

    /** @return array{status: string, reason: string, message: string} */
    private function refused(string $reason, string $message): array
    {
        return ['status' => 'refused', 'reason' => $reason, 'message' => $message];
    }
}
