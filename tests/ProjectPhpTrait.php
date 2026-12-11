<?php

declare(strict_types=1);

namespace App\Tests;

/**
 * Gives the PHP that a test starts a child script with: PHP_BINARY, or tools/php under FrankenPHP (its php-cli mode).
 */
trait ProjectPhpTrait
{
    private const string FRANKENPHP_BINARY = __DIR__ . '/../tools/frankenphp';

    private const string FRANKENPHP_CLI = __DIR__ . '/../tools/php';

    private function projectPhp(): string
    {
        $result = PHP_BINARY;

        if (basename(self::FRANKENPHP_BINARY) === basename(PHP_BINARY)) {
            $result = self::FRANKENPHP_CLI;
        }

        return $result;
    }
}
