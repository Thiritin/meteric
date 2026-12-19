<?php

declare(strict_types=1);

namespace Meteric\Quoting;

use Meteric\Models\Price;

final class TermQuote
{
    private ?Quote $quote = null;

    /** @param  \Closure():Quote  $assemble */
    public function __construct(
        public readonly Price $price,
        private readonly \Closure $assemble,
    ) {}

    /** Assembled on first read: a page lists every term and shows the quotes of a few. */
    public function quote(): Quote
    {
        return $this->quote ??= ($this->assemble)();
    }
}
