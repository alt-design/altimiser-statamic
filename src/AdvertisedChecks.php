<?php

namespace AltDesign\Altimiser;

use AltDesign\Altimiser\Integrations\AltSeo;

/**
 * The exact checks this receiver will act on.
 *
 * Altimiser sends nothing that is not on this list, so what is here is the whole
 * contract, and it leaves out whatever the site has no way to write: the fixes
 * that edit its code are not offered on a site whose code is read-only.
 *
 * Its own class rather than a method on the health endpoint because the list
 * depends on what the site has installed, which is worth being able to test
 * without booting a CMS.
 */
class AdvertisedChecks
{
    public function __construct(private AltSeo $altSeo, private ?CodeWritability $code = null) {}

    /** @return array<int, string> */
    public function all(): array
    {
        $checks = [
            ...config('altimiser.content_checks', []),
            ...config('altimiser.markup_checks', []),
            ...config('altimiser.link_checks', []),
            ...config('altimiser.asset_checks', []),
        ];

        $code = $this->code ?? new CodeWritability;

        if ($code->robots()) {
            $checks = [...$checks, ...config('altimiser.file_checks', [])];
        }

        if (config('altimiser.patch_templates') && $code->templates()) {
            $checks = [...$checks, ...config('altimiser.template_checks', [])];
        }

        // Offering a check we have nowhere to write is worse than not offering
        // it. Altimiser would spend a model call per collection generating
        // markup and then refuse every one of them at the last moment.
        if (! $this->altSeo->schemaEnabled()) {
            $checks = array_diff($checks, ['structured_data.missing', ...config('altimiser.markup_checks', [])]);
        }

        return array_values(array_unique($checks));
    }
}
