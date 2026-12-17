<?php

namespace AltDesign\Altimiser\Applying;

use RuntimeException;

/** Why properties could not be added to a block of structured data, in words for whoever picks it up. */
class CannotMergeMarkup extends RuntimeException
{
    public function __construct(public string $reason, string $message)
    {
        parent::__construct($message);
    }
}
