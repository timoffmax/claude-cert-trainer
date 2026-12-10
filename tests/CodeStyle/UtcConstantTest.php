<?php

declare(strict_types=1);

namespace App\Tests\CodeStyle;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/** The app names its time zone once, in Kernel::TIME_ZONE; no other source file spells it in a string, plain or interpolated. */
final class UtcConstantTest extends TestCase
{
    private const string SOURCE_DIRECTORY = __DIR__ . '/../../src';

    private const string ZONE_PATTERN = '/\bUTC\b/i';

    private const array STRING_TOKENS = [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE];

    public function testOnlyTheKernelSpellsTheTimeZone(): void
    {
        $findings = [];
        $kernelFile = realpath(self::SOURCE_DIRECTORY . '/Kernel.php');
        self::assertIsString($kernelFile);
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::SOURCE_DIRECTORY, RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($files as $file) {
            self::assertInstanceOf(SplFileInfo::class, $file);
            $path = realpath($file->getPathname());
            self::assertIsString($path);

            if (('php' === $file->getExtension()) && ($kernelFile !== $path)) {
                foreach (token_get_all((string)file_get_contents($path)) as $token) {
                    if (is_array($token) && in_array($token[0], self::STRING_TOKENS, strict: true) && (1 === preg_match(self::ZONE_PATTERN, $token[1]))) {
                        $findings[] = "{$path}:{$token[2]}";
                    }
                }
            }
        }

        self::assertSame([], $findings);
    }
}
