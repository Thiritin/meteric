<?php

declare(strict_types=1);

namespace Meteric\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Meteric\Models\Subscription;

/** A canceled subscription runs again. Keep or restore the resource in your provisioner. */
final class SubscriptionReactivated
{
    use Dispatchable;

    public function __construct(public readonly Subscription $subscription) {}
}
