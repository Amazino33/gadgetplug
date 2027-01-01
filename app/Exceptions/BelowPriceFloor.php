<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Validation\ValidationException;

/** A sale priced, or discounted, under the least its goods may go for. */
class BelowPriceFloor extends ValidationException {}
