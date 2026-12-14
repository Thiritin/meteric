<?php

declare(strict_types=1);

namespace Meteric\Exceptions;

/**
 * VIES answered without a verdict. `$error` is its own code, such as
 * `MS_UNAVAILABLE` or `INVALID_REQUESTER_INFO`.
 */
final class ViesRequestFailed extends \RuntimeException
{
    public function __construct(public readonly string $error)
    {
        parent::__construct("meteric: VIES returned no verdict ({$error}).");
    }
}
