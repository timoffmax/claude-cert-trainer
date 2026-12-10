<?php

declare(strict_types=1);

namespace App\Fix;

use UnexpectedValueException;

/**
 * Skips a file entry because the stored fix of its question was saved after the entry.
 */
final class StoredFixNewerException extends UnexpectedValueException
{
}
