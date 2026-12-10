<?php

declare(strict_types=1);

namespace App\Fix;

use RuntimeException;

/**
 * Says that a fixes file is not JSON of the expected format and version; the import writes nothing then.
 */
final class InvalidFixFileException extends RuntimeException
{
}
