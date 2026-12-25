<?php

declare(strict_types=1);

namespace Spora\Plugins\Usage\Services;

use RuntimeException;

/** A speech debit exceeded the owner's balance read under the credit lock. */
final class InsufficientCreditsException extends RuntimeException {}
