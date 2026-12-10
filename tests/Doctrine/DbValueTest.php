<?php

declare(strict_types=1);

namespace App\Tests\Doctrine;

use App\Doctrine\DbValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

final class DbValueTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, int}>
     */
    public static function intValues(): iterable
    {
        yield 'int' => [7, 7];
        yield 'numeric text' => ['42', 42];
        yield 'float' => [3.9, 3];
        yield 'true' => [true, 1];
        yield 'null' => [null, 0];
        yield 'list' => [[5], 0];
        yield 'object' => [new stdClass(), 0];
    }

    #[DataProvider('intValues')]
    public function testToIntCastsAScalarAndGivesZeroOtherwise(mixed $value, int $expected): void
    {
        self::assertSame($expected, DbValue::toInt($value));
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function stringValues(): iterable
    {
        yield 'text' => ['abc', 'abc'];
        yield 'int' => [12, '12'];
        yield 'float' => [1.5, '1.5'];
        yield 'false' => [false, ''];
        yield 'null' => [null, ''];
        yield 'list' => [['a'], ''];
    }

    #[DataProvider('stringValues')]
    public function testToStringCastsAScalarAndGivesEmptyTextOtherwise(mixed $value, string $expected): void
    {
        self::assertSame($expected, DbValue::toString($value));
    }
}
