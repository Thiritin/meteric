<?php

declare(strict_types=1);

namespace Meteric\Enums;

/**
 * What renew() does with an item whose period ended before $at.
 */
enum LateRenewal: string
{
    case CatchUp = 'catch_up';  // roll forward through every elapsed period, each billed, so the periods stay end to end
    case Restart = 'restart';   // open one period from $at; the gap since the old period end is never billed
}
