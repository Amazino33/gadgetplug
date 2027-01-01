<?php

declare(strict_types=1);

namespace App\Exceptions;

use Exception;

/** The branch's records hold less of a product than is being taken from it. */
class InsufficientStock extends Exception {}
