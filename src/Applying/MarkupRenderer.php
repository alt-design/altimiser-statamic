<?php

namespace AltDesign\Altimiser\Applying;

use stdClass;
use Statamic\Facades\Antlers;
use Statamic\Facades\Cascade;

/** What structured data holding Antlers comes to on one page. */
class MarkupRenderer
{
    /** The object it renders to with this page's values in it, or null where that is not valid JSON. */
    public function render(string $markup, object $entry): ?stdClass
    {
        $rendered = json_decode(str_contains($markup, '{{') ? $this->filledIn($markup, $entry) : $markup);

        return $rendered instanceof stdClass ? $rendered : null;
    }

    private function filledIn(string $markup, object $entry): string
    {
        return (string) Antlers::parse($markup, Cascade::instance()->withContent($entry)->hydrate()->toArray());
    }
}
