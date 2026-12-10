<?php

declare(strict_types=1);

namespace App\Tests\Enum;

use App\Enum\CheckFilter;
use PHPUnit\Framework\TestCase;

final class CheckFilterTest extends TestCase
{
    public function testOpenFilterNamesItsThreeCasesAndAsksForNoSingleVerdict(): void
    {
        self::assertSame('Wrong, unsure or low trust, no fix yet', CheckFilter::Open->label());
        self::assertNull(CheckFilter::Open->verdict());
    }
}
