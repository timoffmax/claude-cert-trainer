<?php

declare(strict_types=1);

namespace App\Tests;

/**
 * The end of a "<file> is no valid JSON (<reason>)." message for a syntax error, as a regex part; PHP 8.6 adds the location.
 */
trait JsonErrorPatternTrait
{
    private const string JSON_SYNTAX_ERROR_END = 'is no valid JSON \(Syntax error( near location \d+:\d+)?\)\.$';
}
