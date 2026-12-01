<?php

namespace AltDesign\Altimiser\Applying;

use Statamic\Contracts\Assets\Asset;
use Statamic\Facades\Asset as Assets;
use Statamic\Facades\AssetContainer;
use Throwable;

class AssetApplier implements Applier
{
    use CommitsSavedFiles;

    public function __construct(private GitRepository $git, private TemplateApplier $templates) {}

    public function supports(string $check): bool
    {
        return in_array($check, config('altimiser.asset_checks', []), true);
    }

    /**
     * Alt text belongs to the image, not to the page it happens to appear on. An
     * asset used on nine pages has one description, and writing it nine times
     * into nine entries would be nine chances to disagree with itself.
     *
     * An image served from the site's own files rather than the asset library,
     * a logo in public/img say, has no asset to hold it. The tag a template
     * writes out is then the only place its description can go, and one edit
     * there still covers every page.
     */
    public function apply(ChangeRequest $change, bool $dryRun): ChangeResult
    {
        if (blank($change->suggestedValue) && ! $change->clearsField()) {
            return ChangeResult::skipped(
                $change->id,
                'no_suggestion',
                'There is no replacement value for this change.',
            );
        }

        $source = $change->target['match'] ?? '';
        $asset = $this->locate($source);

        if ($asset === null && $change->clearsField()) {
            return ChangeResult::skipped(
                $change->id,
                'not_clearable',
                "No asset in this site matches {$source}, and a template edit cannot be cleared by a revert.",
            );
        }

        if ($asset === null) {
            return $this->inTemplate($change, $dryRun, $source);
        }

        $field = $this->field($asset);

        if ($field === null) {
            $candidates = implode(' or ', config('altimiser.fields.image', []));

            return ChangeResult::skipped(
                $change->id,
                'no_field',
                "The asset blueprint has no {$candidates} field, so there is nowhere to put this that the "
                .'site would render.',
            );
        }

        $stored = $asset->get($field);

        // Casting straight to a string is what took the whole batch down when a
        // site's alt field turned out to be a group rather than a text input.
        // A field holding something other than text is a blueprint we cannot
        // write into, which is a skip with a reason, not a fatal.
        if ($stored !== null && ! is_scalar($stored)) {
            return ChangeResult::skipped(
                $change->id,
                'not_text',
                "{$field} on this asset holds ".gettype($stored).' rather than text, so there is nothing here to replace.',
            );
        }

        $current = (string) $stored;
        $location = ['type' => 'asset', 'asset' => $asset->id(), 'field' => $field];

        if ($change->clearsField()) {
            return $this->clear($change, $asset, $field, $current, $location, $dryRun);
        }

        if ($current === $change->suggestedValue) {
            return ChangeResult::alreadyApplied($change->id, $location, "{$field} already says this.");
        }

        // Alt text is stored in the asset's meta file, which is a tracked file
        // like any other, so it needs committing for the same reason a template
        // edit does.
        $file = $this->metaFile($asset);
        $blocked = $this->gitBlocker($file);

        if ($blocked !== null) {
            return $blocked->withId($change->id);
        }

        if ($dryRun) {
            return ChangeResult::applied($change->id, $location, $current, $change->suggestedValue);
        }

        $headBefore = $this->headBefore($file);

        $asset->set($field, $change->suggestedValue)->save();

        $committed = $this->commitSaved($file, $headBefore, $change);

        if ($committed === null) {
            $asset->set($field, $current)->save();

            return ChangeResult::failed(
                $change->id,
                'write_failed',
                "The edit to {$file} could not be committed, so it was put back.",
            );
        }

        return ChangeResult::applied($change->id, [...$location, ...$committed], $current, $change->suggestedValue);
    }

    /**
     * Takes the description off an image Altimiser filled in, so the asset goes
     * back to having none. Only while it still says what Altimiser wrote.
     *
     * @param  array<string, mixed>  $location
     */
    private function clear(ChangeRequest $change, Asset $asset, string $field, string $current, array $location, bool $dryRun): ChangeResult
    {
        if ($current === '') {
            return ChangeResult::alreadyApplied($change->id, $location, "{$field} is already empty.");
        }

        if ($current !== (string) $change->currentValue) {
            return ChangeResult::skipped(
                $change->id,
                'value_changed',
                "The {$field} field has changed since Altimiser wrote it, so it was left alone.",
            );
        }

        $file = $this->metaFile($asset);
        $blocked = $this->gitBlocker($file);

        if ($blocked !== null) {
            return $blocked->withId($change->id);
        }

        if ($dryRun) {
            return ChangeResult::applied($change->id, $location, $current, null);
        }

        $headBefore = $this->headBefore($file);

        $asset->remove($field)->save();

        $committed = $this->commitSaved($file, $headBefore, $change);

        if ($committed === null) {
            $asset->set($field, $current)->save();

            return ChangeResult::failed(
                $change->id,
                'write_failed',
                "The edit to {$file} could not be committed, so it was put back.",
            );
        }

        return ChangeResult::applied($change->id, [...$location, ...$committed], $current, null);
    }

    /**
     * Null where the container is on a remote disk, which git cannot speak for,
     * and where the asset's meta lives in the database: its path is still worked
     * out from the disk, but nothing is ever written there.
     */
    private function metaFile(Asset $asset): ?string
    {
        try {
            $path = $asset->container()->disk()->filesystem()->path($asset->metaPath());
        } catch (Throwable) {
            return null;
        }

        if (! is_string($path) || ! str_starts_with($path, base_path().DIRECTORY_SEPARATOR)) {
            return null;
        }

        if (! is_file($path) && $this->keepsMetaInDatabase($asset)) {
            return null;
        }

        return substr($path, strlen(base_path()) + 1);
    }

    /**
     * A file-driven asset with no meta file yet gets one written on its first
     * save, so an absent file only means "not in a file" for the database driver.
     */
    private function keepsMetaInDatabase(Asset $asset): bool
    {
        return $asset instanceof \Statamic\Eloquent\Assets\Asset;
    }

    /**
     * With no asset to hold the description, the template that writes the tag
     * out is the only other place it can go, where patch_templates allows.
     */
    private function inTemplate(ChangeRequest $change, bool $dryRun, string $source): ChangeResult
    {
        $result = config('altimiser.patch_templates') ? $this->templates->apply($change, $dryRun) : null;

        return $result === null || $result->reason === 'no_match'
            ? ChangeResult::skipped(
                $change->id,
                'no_match',
                "No asset in this site matches {$source}, and no template writes its tag out to edit instead.",
            )
            : $result;
    }

    /**
     * The URL in the markup is usually a Glide transform rather than the asset
     * itself, so the original path is read back out of it before asking Statamic.
     * Glide encodes each part of that path, so image-(4).png arrives as
     * image-%284%29.png and is decoded before it names a file. A transform of an
     * asset arrives under containers, and one of a URL under paths.
     */
    private function locate(string $source): ?Asset
    {
        $path = rawurldecode(parse_url($source, PHP_URL_PATH) ?: $source);

        if (preg_match('#/cached-img/containers/([^/]+)/(.+)/[0-9a-f]{32}/[^/]+$#', $path, $matches) === 1) {
            return AssetContainer::find($matches[1])?->asset($matches[2]);
        }

        if (preg_match('#/cached-img/paths/(.+)/[0-9a-f]{32}/[^/]+$#', $path, $matches) === 1) {
            return Assets::findByUrl('/'.ltrim($matches[1], '/'));
        }

        return Assets::findByUrl($path);
    }

    /**
     * Writing to a field the blueprint does not have would save without error and
     * render nowhere, which is the worst of both: reported as done, invisible on
     * the page.
     */
    private function field(Asset $asset): ?string
    {
        $fields = $asset->blueprint()?->fields()->all()->keys()->all() ?? [];

        foreach (config('altimiser.fields.image', []) as $candidate) {
            if (in_array($candidate, $fields, true)) {
                return $candidate;
            }
        }

        return null;
    }
}
