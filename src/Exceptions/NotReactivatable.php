<?php

declare(strict_types=1);

namespace Meteric\Exceptions;

/** Only a canceled subscription can be reactivated. */
final class NotReactivatable extends \LogicException {}
