<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * A change to the members' list that was not made. The message is shown to the administrator.
 */
class MemberListChangeRefused extends RuntimeException {}
