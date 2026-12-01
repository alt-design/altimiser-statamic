<?php

namespace AltDesign\Altimiser\Drafts;

use AltDesign\Altimiser\Integrations\AltSeo;
use Statamic\Contracts\Assets\Asset;
use Statamic\Contracts\Entries\Entry;
use Statamic\Facades\Asset as Assets;
use Statamic\Facades\AssetContainer as AssetContainers;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;

/**
 * The images Altimiser sends with a draft, found in the asset library they were
 * saved to beforehand, and the featured one put where the blueprint keeps a
 * page's image.
 *
 * Only an assets field that draws on the image's own container can hold it, so
 * an image field elsewhere is passed over rather than given a path it cannot
 * resolve.
 */
class DraftImages
{
    /** @var array<int, string> */
    private array $featuredNames = ['featured_image', 'image', 'hero_image', 'main_image', 'cover_image', 'thumbnail', 'hero', 'photo'];

    private string $socialField = 'alt_seo_social_image';

    /** Alt SEO's own blueprint draws its social image from this container. */
    private string $socialContainer = 'assets';

    public function __construct(private AltSeo $altSeo) {}

    /**
     * The images that are in the asset library, and a note for each that is not.
     *
     * @param  array<int, array{asset: string, place: string, alt?: ?string}>  $images
     * @return array{0: array<int, array{asset: Asset, place: string, alt: string}>, 1: array<int, string>}
     */
    public function find(array $images): array
    {
        $found = [];
        $notes = [];

        foreach ($images as $image) {
            $asset = Assets::find($image['asset']);

            if ($asset === null) {
                $notes[] = "The image {$image['asset']} is not in the asset library, so it was left out.";

                continue;
            }

            $found[] = ['asset' => $asset, 'place' => $image['place'], 'alt' => (string) ($image['alt'] ?? '')];
        }

        return [$found, $notes];
    }

    /**
     * Sets the featured image in the blueprint's image field and in Alt SEO's
     * social image, where each can hold it.
     *
     * @return ?string a note saying where the image is, when the blueprint had no image field for it
     */
    public function feature(Entry $entry, Blueprint $blueprint, Asset $asset): ?string
    {
        $field = $this->featuredField($blueprint, $asset);
        $social = $this->takesSocialImage($blueprint, $asset);

        if ($field !== null) {
            $entry->set($field->handle(), (int) $field->get('max_files') === 1 ? $asset->path() : [$asset->path()]);
        }

        if ($social) {
            $entry->set($this->socialField, $asset->path());
        }

        if ($field !== null) {
            return null;
        }

        $only = $social ? ' other than its social image' : '';

        return "The featured image is in the asset library at {$asset->path()}, as the {$blueprint->title()} blueprint has no image field for it{$only}.";
    }

    /** An assets field named like a page's image, or failing that any with image in its name. */
    private function featuredField(Blueprint $blueprint, Asset $asset): ?Field
    {
        $fields = $blueprint->fields()->all()
            ->filter(fn (Field $field): bool => $field->type() === 'assets' && ! str_starts_with($field->handle(), 'alt_seo_') && $this->holds($field, $asset));

        foreach ($this->featuredNames as $name) {
            if ($fields->has($name)) {
                return $fields->get($name);
            }
        }

        return $fields->first(fn (Field $field): bool => str_contains($field->handle(), 'image'));
    }

    private function takesSocialImage(Blueprint $blueprint, Asset $asset): bool
    {
        $field = $blueprint->field($this->socialField);

        if ($field !== null) {
            return $this->holds($field, $asset);
        }

        return $this->altSeo->installed() && $asset->containerHandle() === $this->socialContainer;
    }

    /** Whether the field draws on the image's container, which a field naming none does only on a site with one. */
    private function holds(Field $field, Asset $asset): bool
    {
        $containers = AssetContainers::all();
        $container = $field->get('container') ?? ($containers->count() === 1 ? $containers->first()->handle() : null);

        return $container === $asset->containerHandle();
    }
}
