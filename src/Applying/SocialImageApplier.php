<?php

namespace AltDesign\Altimiser\Applying;

use AltDesign\Altimiser\Drafts\DraftImages;
use AltDesign\Altimiser\Integrations\AltSeo;
use Illuminate\Support\Facades\File;
use Statamic\Contracts\Assets\Asset;
use Statamic\Facades\Asset as Assets;
use Statamic\Facades\YAML;
use Throwable;

/**
 * Sharing images, which Alt SEO reads from the site's settings file for the
 * default and from an entry's own field for a page.
 *
 * Alt SEO's own settings helper is not used: it cannot be relied on to write,
 * so the file is read and written here, keeping every other key as it was.
 */
class SocialImageApplier implements Applier
{
    use CommitsSavedFiles;

    private string $settingsFile = 'content/alt-seo/settings.yaml';

    private string $defaultKey = 'alt_seo_social_image_default';

    private string $containerKey = 'alt_seo_asset_container';

    private string $pageField = 'alt_seo_social_image';

    public function __construct(
        private ContentResolver $content,
        private GitRepository $git,
        private AltSeo $altSeo,
        private DraftImages $images,
    ) {}

    public function supports(string $check): bool
    {
        return in_array($check, config('altimiser.social_image_checks', []), true);
    }

    public function apply(ChangeRequest $change, bool $dryRun): ChangeResult
    {
        if (blank($change->suggestedValue) && ! $change->clearsField()) {
            return ChangeResult::skipped($change->id, 'no_suggestion', 'There is no image to use for this change.');
        }

        return $change->check === 'social_image.site'
            ? $this->applyToSite($change, $dryRun)
            : $this->applyToPage($change, $dryRun);
    }

    private function applyToSite(ChangeRequest $change, bool $dryRun): ChangeResult
    {
        if (! $this->altSeo->installed()) {
            return ChangeResult::skipped($change->id, 'no_alt_seo', 'Alt SEO is not installed on this site, so there is nowhere to set a sharing image.');
        }

        $settings = $this->settings();
        $container = $this->settingsContainer($settings);
        $asset = $this->assetFor($change);

        if ($asset instanceof ChangeResult) {
            return $asset;
        }

        if ($asset !== null && $asset->containerHandle() !== $container) {
            return ChangeResult::skipped(
                $change->id,
                'wrong_container',
                "Alt SEO reads sharing images from the {$container} container, and this image is in {$asset->containerHandle()}.",
            );
        }

        $current = $this->path($settings[$this->defaultKey] ?? null);
        $from = $current === null ? null : "{$container}::{$current}";
        $to = $asset?->id();
        $location = ['type' => 'settings', 'key' => $this->defaultKey, 'file' => $this->settingsFile];

        if ($from === $to) {
            return ChangeResult::alreadyApplied($change->id, $location, $to === null ? 'The default sharing image is already empty.' : 'The default sharing image is already this image.');
        }

        if ($from !== $this->expected($change)) {
            return $change->revert
                ? ChangeResult::skipped($change->id, 'value_changed', 'The default sharing image has changed since, so it was left in place.')
                : ChangeResult::skipped($change->id, 'default_present', 'The site already has a default sharing image, which was left in place.');
        }

        $blocked = $this->gitBlocker($this->existingSettingsFile());

        if ($blocked !== null) {
            return $blocked->withId($change->id);
        }

        if ($dryRun) {
            return ChangeResult::applied($change->id, $location, $from, $to);
        }

        $headBefore = $this->headBefore($this->settingsFile);

        try {
            $this->writeSettings($asset === null ? $this->without($settings, $this->defaultKey) : [...$settings, $this->defaultKey => $asset->path()]);
        } catch (Throwable $exception) {
            return ChangeResult::failed($change->id, 'write_failed', $exception->getMessage());
        }

        $committed = $this->commitSaved($this->settingsFile, $headBefore, $change);

        if ($committed === null) {
            $this->putBackSettings($settings);

            return ChangeResult::failed($change->id, 'write_failed', "The edit to {$this->settingsFile} could not be committed, so it was put back.");
        }

        return ChangeResult::applied($change->id, [...$location, ...$committed], $from, $to);
    }

    private function applyToPage(ChangeRequest $change, bool $dryRun): ChangeResult
    {
        $entry = $this->content->find($change->path());

        if ($entry === null) {
            return ChangeResult::skipped($change->id, 'not_found', "Nothing editable answers to {$change->path()}.");
        }

        $asset = $this->assetFor($change);

        if ($asset instanceof ChangeResult) {
            return $asset;
        }

        $field = $entry->blueprint()?->field($this->pageField);

        if ($field === null || ($asset !== null && ! $this->images->holds($field, $asset))) {
            return ChangeResult::skipped(
                $change->id,
                'no_field',
                "The {$entry->collectionHandle()} collection's blueprint has no {$this->pageField} field that holds this image.",
            );
        }

        $raw = $entry->get($this->pageField);
        $current = $this->path($raw);
        $container = $this->images->containerOf($field) ?? $asset?->containerHandle();
        $from = $current === null ? null : "{$container}::{$current}";
        $to = $asset?->id();
        $location = ['type' => 'entry', 'id' => $entry->id(), 'collection' => $entry->collectionHandle(), 'field' => $this->pageField];

        if ($from === $to) {
            return ChangeResult::alreadyApplied($change->id, $location, $to === null ? 'The sharing image is already empty.' : 'The sharing image is already this image.');
        }

        if ($from !== $this->expected($change)) {
            return ChangeResult::skipped($change->id, 'value_changed', "The {$this->pageField} field holds a different image, which was left in place.");
        }

        $file = RecordFile::relative($entry);
        $blocked = $this->gitBlocker($file);

        if ($blocked !== null) {
            return $blocked->withId($change->id);
        }

        if ($dryRun) {
            return ChangeResult::applied($change->id, $location, $from, $to);
        }

        $headBefore = $this->headBefore($file);

        try {
            $this->setField($entry, $asset?->path());
        } catch (Throwable $exception) {
            return ChangeResult::failed($change->id, 'write_failed', $exception->getMessage());
        }

        $committed = $this->commitSaved($file, $headBefore, $change);

        if ($committed === null) {
            $this->setField($entry, blank($raw) ? null : $raw);

            return ChangeResult::failed($change->id, 'write_failed', "The edit to {$file} could not be committed, so it was put back.");
        }

        return ChangeResult::applied($change->id, [...$location, ...$committed], $from, $to);
    }

    /** The image the change expects to find in place, which for a new one is none. */
    private function expected(ChangeRequest $change): ?string
    {
        return blank($change->currentValue) ? null : $change->currentValue;
    }

    /** The asset to set, null when the change clears the field, or the result that refuses it. */
    private function assetFor(ChangeRequest $change): Asset|ChangeResult|null
    {
        if ($change->clearsField()) {
            return null;
        }

        return Assets::find($change->suggestedValue)
            ?? ChangeResult::skipped($change->id, 'not_found', "The image {$change->suggestedValue} is not in the asset library.");
    }

    private function setField(object $entry, mixed $value): void
    {
        blank($value)
            ? $entry->remove($this->pageField)->save()
            : $entry->set($this->pageField, $value)->save();
    }

    /** The path of a single image, whether the field stored it as a string or a list. */
    private function path(mixed $value): ?string
    {
        $value = is_array($value) ? ($value[0] ?? null) : $value;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @param  array<string, mixed>  $settings */
    private function settingsContainer(array $settings): string
    {
        return $this->path($settings[$this->containerKey] ?? null) ?? 'assets';
    }

    /** @return array<string, mixed> */
    private function settings(): array
    {
        $path = base_path($this->settingsFile);

        return is_file($path) ? (YAML::parse((string) file_get_contents($path)) ?: []) : [];
    }

    /**
     * Left to git only when the file exists: a file about to be created is
     * untracked, which would read as somebody's uncommitted work.
     */
    private function existingSettingsFile(): ?string
    {
        return is_file(base_path($this->settingsFile)) ? $this->settingsFile : null;
    }

    /** @param  array<string, mixed>  $settings */
    private function writeSettings(array $settings): void
    {
        $path = base_path($this->settingsFile);

        File::ensureDirectoryExists(dirname($path));
        File::put($path, YAML::dump($settings));
    }

    /**
     * @param  array<string, mixed>  $before  what the file held, empty when it did not exist
     */
    private function putBackSettings(array $before): void
    {
        $before === [] ? File::delete(base_path($this->settingsFile)) : $this->writeSettings($before);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function without(array $settings, string $key): array
    {
        unset($settings[$key]);

        return $settings;
    }
}
