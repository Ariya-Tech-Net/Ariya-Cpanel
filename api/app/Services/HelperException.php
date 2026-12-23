<?php

namespace App\Services;

use RuntimeException;

/** The root helper refused or failed; the message is safe to show an admin. */
class HelperException extends RuntimeException
{
}
