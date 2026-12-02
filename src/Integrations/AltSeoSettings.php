<?php

namespace AltDesign\Altimiser\Integrations;

use AltDesign\AltSeo\Helpers\Data;
use Illuminate\Support\Facades\File;
use Statamic\Addons\FileSettingsRepository;
use Statamic\Eloquent\AddonSettings\AddonSettingsRepository as EloquentSettingsRepository;
use Statamic\Contracts\Addons\SettingsRepository;
use Statamic\Facades\Addon;
use Statamic\Facades\YAML;
use Throwable;

/**
 * Where Alt SEO keeps this site's settings, which depends on the Statamic and
 * Alt SEO versions and on where the site stores addon settings.
 *
 * Before addon settings existed the only home was content/alt-seo/settings.yaml.
 * Where they exist, Alt SEO reads the stored record in resources/addons or in
 * the database, and falls back to the old file only while no record exists, so
 * a value written to the old file after that is ignored.
 */
class AltSeoSettings
{
    public const LEGACY = 'legacy';

    public const RESOURCES = 'resources';

    public const DATABASE = 'database';

    public const UNKNOWN = 'unknown';

    private string $package = 'alt-design/alt-seo';

    private string $legacyFile = 'content/alt-seo/settings.yaml';

    private ?string $source = null;

    /** @param  class-string  $settingsHelper  Alt SEO's class for reading its settings */
    public function __construct(private string $settingsHelper = Data::class) {}

    /** One of legacy, resources, database or unknown. */
    public function source(): string
    {
        return $this->source ??= $this->detect();
    }

    /** Whether this receiver can write the settings where Alt SEO reads them. */
    public function writable(): bool
    {
        return in_array($this->source(), [self::LEGACY, self::RESOURCES], true);
    }

    /** The file a write lands in, relative to the project, or null where there is no file. */
    public function file(): ?string
    {
        return match ($this->source()) {
            self::LEGACY => $this->legacyFile,
            self::RESOURCES => $this->resourcesFile(),
            default => null,
        };
    }

    /**
     * What Alt SEO is reading now. With no stored record yet it reads the old
     * file, so that is where the first write starts from.
     *
     * @return array<string, mixed>
     */
    public function read(): array
    {
        $file = $this->file();

        if ($file === null) {
            return [];
        }

        return $this->parse(is_file(base_path($file)) ? $file : $this->legacyFile);
    }

    /** The exact contents of the file a write lands in, or null when it does not exist. */
    public function raw(): ?string
    {
        $file = $this->file();

        return $file !== null && is_file(base_path($file)) ? (string) file_get_contents(base_path($file)) : null;
    }

    /** @param  array<string, mixed>  $settings */
    public function write(array $settings): void
    {
        $path = base_path((string) $this->file());

        File::ensureDirectoryExists(dirname($path));
        File::put($path, YAML::dump($settings));

        $this->forgetCached();
    }

    /** Puts the file back as it was, removing it when it did not exist. */
    public function restore(?string $raw): void
    {
        $path = base_path((string) $this->file());

        $raw === null ? File::delete($path) : File::put($path, $raw);

        $this->forgetCached();
    }

    private function detect(): string
    {
        if (! $this->addonSettingsSupported()) {
            return self::LEGACY;
        }

        try {
            $repository = app(SettingsRepository::class);
        } catch (Throwable) {
            return self::UNKNOWN;
        }

        if ($repository instanceof FileSettingsRepository) {
            return self::RESOURCES;
        }

        return $repository instanceof EloquentSettingsRepository ? self::DATABASE : self::UNKNOWN;
    }

    /**
     * Whether Alt SEO reads addon settings. Only 1.7 onwards does, and says so;
     * an earlier one reads the old file even where Statamic has addon settings.
     */
    private function addonSettingsSupported(): bool
    {
        try {
            return class_exists($this->settingsHelper)
                && method_exists($this->settingsHelper, 'addonSettingsSupported')
                && $this->settingsHelper::addonSettingsSupported();
        } catch (Throwable) {
            return false;
        }
    }

    private function resourcesFile(): string
    {
        $slug = Addon::get($this->package)?->slug() ?? 'alt-seo';

        return ltrim(str_replace(base_path(), '', resource_path("addons/{$slug}.yaml")), DIRECTORY_SEPARATOR);
    }

    /** @return array<string, mixed> */
    private function parse(string $file): array
    {
        $path = base_path($file);

        if (! is_file($path)) {
            return [];
        }

        $parsed = YAML::parse((string) file_get_contents($path));

        return is_array($parsed) ? $parsed : [];
    }

    /**
     * Alt SEO holds the settings it read for the rest of the request, so a
     * long-lived process would go on serving the old values without this.
     */
    private function forgetCached(): void
    {
        app()->forgetInstance('alt-seo.settings');
    }
}
