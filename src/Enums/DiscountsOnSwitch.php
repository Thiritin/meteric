<?php

declare(strict_types=1);

namespace Meteric\Enums;

/**
 * What a term switch does to the discounts running on the item. The window
 * already delivered keeps its share either way; only the new term differs.
 */
enum DiscountsOnSwitch: string
{
    case Keep = 'keep';  // the new term spends the discount's remaining terms, one per period billed
    case End = 'end';    // every discount on the item is canceled at the switch; the new term is billed without it
}
