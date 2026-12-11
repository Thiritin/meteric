<?php

declare(strict_types=1);

namespace Meteric\Contracts;

use Meteric\Models\SubscriptionItem;

/**
 * Which subscription items have their usage billed. An item it refuses still
 * records usage and rates it for reading through `UsageRollup::rate()`, but no
 * path raises a usage charge for it: rollup, an immediate cancel, a term
 * switch, a catch-up, and the usage lines of a preview.
 *
 * Bind one in the container. Nothing bound bills every item's usage.
 */
interface UsageGate
{
    public function billsUsage(SubscriptionItem $item): bool;
}
