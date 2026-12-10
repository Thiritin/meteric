<?php

declare(strict_types=1);

namespace Meteric\Exceptions;

/** A booked addon or option has no price on the term an item is moving to, so the move is refused. */
final class TermNotPriced extends \InvalidArgumentException
{
    /** @param  list<string>  $unpriced  names of the addons and options without a price */
    public function __construct(string $message, private readonly array $unpriced = [])
    {
        parent::__construct($message);
    }

    /** @return list<string> */
    public function unpriced(): array
    {
        return $this->unpriced;
    }
}
