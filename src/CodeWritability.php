<?php

namespace AltDesign\Altimiser;

/**
 * Whether this site can write to its own code.
 *
 * A site running from a read-only image cannot take a template edit, a patch or
 * a new robots.txt, and finding that out one change at a time, after Altimiser
 * has already done the work to produce each of them, is the wrong moment. So it
 * is worked out from the paths themselves and advertised up front.
 *
 * Detected rather than configured because a site's image is the thing that
 * knows: the same release is writable on a developer's machine and read-only in
 * the cluster. altimiser.code_writable overrides it either way.
 *
 * This is deliberately about the filesystem only. Whether git is switched on
 * says how an edit is recorded, not whether one can be made.
 */
class CodeWritability
{
    public const REASON = 'code_read_only';

    public const MESSAGE = 'This site cannot write to its own code, so this fix is not applied here.';

    /** Whether the literal template fixes can write where templates live. */
    public function templates(): bool
    {
        return $this->decide(fn (): bool => $this->directoriesWritable(config('altimiser.template_paths', [])));
    }

    /** Whether an agent's patch can write across the paths it is allowed to touch. */
    public function patches(): bool
    {
        $paths = config('altimiser.patch_paths') ?: config('altimiser.template_paths', []);

        return $this->decide(fn (): bool => $this->directoriesWritable($paths));
    }

    public function robots(): bool
    {
        return $this->decide(fn (): bool => $this->robotsWritable());
    }

    /** @return array{templates: bool, patches: bool, robots: bool, forced: ?bool} */
    public function state(): array
    {
        return [
            'templates' => $this->templates(),
            'patches' => $this->patches(),
            'robots' => $this->robots(),
            'forced' => $this->forced(),
        ];
    }

    private function forced(): ?bool
    {
        $setting = config('altimiser.code_writable');

        return $setting === null ? null : filter_var($setting, FILTER_VALIDATE_BOOLEAN);
    }

    /** @param callable(): bool $detect */
    private function decide(callable $detect): bool
    {
        return $this->forced() ?? $detect();
    }

    /**
     * A directory that does not exist is not a reason to say no: a site with no
     * blueprints folder has nothing there to protect, and one that has it
     * read-only will say so about the folders it does have.
     *
     * @param  array<int, string>  $directories
     */
    private function directoriesWritable(array $directories): bool
    {
        foreach ($directories as $directory) {
            $path = base_path($directory);

            if (is_dir($path) && ! is_writable($path)) {
                return false;
            }
        }

        return true;
    }

    private function robotsWritable(): bool
    {
        $file = base_path('public/robots.txt');

        return is_file($file) ? is_writable($file) : is_dir(dirname($file)) && is_writable(dirname($file));
    }
}
