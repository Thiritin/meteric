<?php

declare(strict_types=1);

namespace Meteric\Contracts;

/**
 * A resolver that charges every amount in one context the same share: the
 * amount times `resolve()->rate`, rounded half up, on the amount itself or,
 * in a tax-inclusive context, on the amount divided by one plus the rate and
 * rounded half up. `TermSheet` taxes a whole list in SQL on that promise.
 */
interface ProportionalTaxResolver extends TaxResolver {}
