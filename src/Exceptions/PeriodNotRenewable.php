<?php

declare(strict_types=1);

namespace Meteric\Exceptions;

/** One period cannot be bought on the given price: the item is not active or has no period, the subscription does not bill, the price is not a recurring in-advance term of the item's product in the subscription's currency, or a plan change is pending. */
final class PeriodNotRenewable extends \LogicException {}
