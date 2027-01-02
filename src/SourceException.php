<?php

declare(strict_types=1);

namespace Studstash;

/**
 * A source could not deliver a set; the message goes to the log and the UI. The code UNKNOWN says
 * that the source answered and does not have the set (#225), any other code that asking it failed.
 */
final class SourceException extends \RuntimeException
{
    /** The source answered: it does not know the set or has nothing for it. */
    public const UNKNOWN = 1;

    /** True when the source answered that it does not have the set, false when asking it failed. */
    public function unknown(): bool
    {
        return $this->getCode() === self::UNKNOWN;
    }
}
