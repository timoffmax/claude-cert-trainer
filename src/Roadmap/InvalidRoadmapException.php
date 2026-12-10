<?php

declare(strict_types=1);

namespace App\Roadmap;

use RuntimeException;

/**
 * Says that a roadmap file is missing or breaks a rule of its format; the message names the file and the key.
 */
final class InvalidRoadmapException extends RuntimeException
{
}
