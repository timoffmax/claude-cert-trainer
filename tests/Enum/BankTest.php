<?php

declare(strict_types=1);

namespace App\Tests\Enum;

use App\Enum\Bank;
use PHPUnit\Framework\TestCase;

final class BankTest extends TestCase
{
    public function testOnlyTheBanksWhoseQuestionsAppendCodeTellSo(): void
    {
        $appending = array_filter(Bank::cases(), static fn (Bank $bank): bool => $bank->appendsCode());

        self::assertSame([Bank::Private], array_values($appending));
    }

    public function testEveryBankHasThePageName(): void
    {
        self::assertSame('Claude Architect', Bank::ClaudeArchitect->label());
        self::assertSame('Claude Developer', Bank::ClaudeDeveloper->label());
        self::assertSame('Private packs', Bank::Private->label());
    }
}
