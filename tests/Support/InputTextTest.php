<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Support\InputText;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class InputTextTest extends TestCase
{
    public function testAListOrAMissingFieldReadsAsEmptyAndANumberAsItsText(): void
    {
        $input = Request::create('/', Request::METHOD_POST, ['mode' => 'exam', 'length' => 20, 'scope' => ['php']])->request;

        self::assertSame('exam', InputText::of($input, 'mode'));
        self::assertSame('20', InputText::of($input, 'length'));
        self::assertSame('', InputText::of($input, 'scope'));
        self::assertSame('', InputText::of($input, 'source'));
    }
}
