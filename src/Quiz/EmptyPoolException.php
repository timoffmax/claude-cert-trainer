<?php

declare(strict_types=1);

namespace App\Quiz;

use RuntimeException;

/**
 * Says that no question matches the setup, so no attempt can start.
 */
final class EmptyPoolException extends RuntimeException
{
    private const string MESSAGE = 'No question matches this setup.';

    /**
     * Sets the message the setup page shows.
     */
    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
