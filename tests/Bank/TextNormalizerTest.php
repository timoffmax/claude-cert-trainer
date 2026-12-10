<?php

declare(strict_types=1);

namespace App\Tests\Bank;

use App\Bank\TextNormalizer;
use PHPUnit\Framework\TestCase;

final class TextNormalizerTest extends TestCase
{
    public function testComposesTrimsCollapsesAndLowercases(): void
    {
        $decomposed = "  Caf\u{0065}\u{0301}\n\t IS   Open ";

        self::assertSame("caf\u{00e9} is open", new TextNormalizer()->normalize($decomposed));
    }

    public function testSameNormalisedTextGivesTheSameHash(): void
    {
        $normalizer = new TextNormalizer();

        self::assertSame($normalizer->hash('Which  ONE?', 12), $normalizer->hash(' which one? ', 12));
        self::assertSame(12, strlen($normalizer->hash('x', 12)));
    }

    public function testKeepsTheCaseWhenAsked(): void
    {
        $normalizer = new TextNormalizer();

        self::assertSame('MyMethod();', $normalizer->normalize("  MyMethod();\n", keepsCase: true));
        self::assertNotSame($normalizer->hash('Yes', 12, keepsCase: true), $normalizer->hash('YES', 12, keepsCase: true));
        self::assertSame($normalizer->hash('Yes', 12, keepsCase: true), $normalizer->hash(' Yes  ', 12, keepsCase: true));
    }
}
