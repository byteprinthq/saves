<?php

declare(strict_types=1);

namespace Saves;

use RuntimeException;

/** Something cannot be done. The message is the word the page has a sentence for (resources/lang, "stops"), the detail a name for that sentence. */
final class Refused extends RuntimeException
{
    public function __construct(string $why, public readonly ?string $detail = null)
    {
        parent::__construct($why);
    }

    /** A "no" to a person is no failure: the panel would write it down and show the extension as broken. */
    public function report(): bool
    {
        return true;
    }
}
