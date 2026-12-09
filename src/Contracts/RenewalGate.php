<?php

declare(strict_types=1);

namespace Meteric\Contracts;

use Meteric\Models\Subscription;

/**
 * Which due subscriptions `meteric:run` renews. One it refuses is left alone
 * by the tick, usage rollup included, and renews only when the host calls
 * renew() for it, as a site does where a period is bought by request.
 *
 * Bind one in the container. Nothing bound renews every due subscription.
 */
interface RenewalGate
{
    public function renewsOnTick(Subscription $subscription): bool;
}
