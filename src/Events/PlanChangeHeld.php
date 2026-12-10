<?php

declare(strict_types=1);

namespace Meteric\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Meteric\Exceptions\TermNotPriced;
use Meteric\Models\SubscriptionItem;

/** A scheduled plan change did not land at its renewal and stays pending on the item. */
final class PlanChangeHeld
{
    use Dispatchable;

    public function __construct(
        public readonly SubscriptionItem $item,
        public readonly TermNotPriced $reason,
    ) {}
}
