<?php

declare(strict_types=1);

namespace Meteric\Contracts;

use Meteric\Models\MeterDimension;
use Meteric\Models\SubscriptionItem;

/**
 * How much of a dimension one subscription item may use before overage is
 * charged. Every rating path goes through it: `UsageRollup::rate()`, the
 * charge a rollup raises, late usage, and the usage lines of a preview.
 *
 * Bind one in the container. Nothing bound rates every item against the
 * dimension's own `included_qty`.
 */
interface UsageAllowance
{
    public function includedFor(SubscriptionItem $item, MeterDimension $dimension): float;
}
