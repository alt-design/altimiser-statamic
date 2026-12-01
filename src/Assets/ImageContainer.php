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
 */
class ImageContainer
{
    public function resolve(): ?AssetContainer
    {
        $named = AssetContainers::findByHandle((string) config('altimiser.assets.container'));

        if ($named !== null) {
            return $named;
        }

        $all = AssetContainers::all();

        return $all->count() === 1 ? $all->first() : null;
    }
}
