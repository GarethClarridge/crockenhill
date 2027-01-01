<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** The model answered, but not in a form that can be used. */
class UnreadableSongScriptureAnswer extends RuntimeException {}
