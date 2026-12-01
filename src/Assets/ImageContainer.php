<?php

namespace AltDesign\Altimiser\Assets;

use Statamic\Contracts\Assets\AssetContainer;
use Statamic\Facades\AssetContainer as AssetContainers;

/**
 * The asset container Altimiser's images are saved into.
 *
 * The one the settings name, or the site's only container when that name is
 * not one it has. A site with several containers and no match is left to say
 * which, because guessing would put an image in a library nobody chose.
 *
 * A private container is no use, since its files have no public URL, and a
 * local disk that cannot be written to would only fail on the first image.
 * Remote disks are not probed: a test write on every health check is not worth
 * knowing what the first real one will tell us.
 */
class ImageContainer
{
    public function resolve(): ?AssetContainer
    {
        $container = $this->find();

        return $container !== null && ! $container->private() && $this->writable($container) ? $container : null;
    }

    private function find(): ?AssetContainer
    {
        $named = AssetContainers::findByHandle((string) config('altimiser.assets.container'));

        if ($named !== null) {
            return $named;
        }

        $all = AssetContainers::all();

        return $all->count() === 1 ? $all->first() : null;
    }

    private function writable(AssetContainer $container): bool
    {
        $forced = config('altimiser.code_writable');

        if ($forced !== null) {
            return filter_var($forced, FILTER_VALIDATE_BOOLEAN);
        }

        $disk = config("filesystems.disks.{$container->diskHandle()}");

        if (($disk['driver'] ?? null) !== 'local' || ! is_string($disk['root'] ?? null) || ! is_dir($disk['root'])) {
            return true;
        }

        return is_writable($disk['root']);
    }
}
