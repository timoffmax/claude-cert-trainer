<?php

declare(strict_types=1);

namespace App\Tests\Enum;

use App\Bank\BankFolders;
use App\Enum\Bank;
use App\Enum\Certification;
use App\Enum\Pack;
use PHPUnit\Framework\TestCase;

final class PackTest extends TestCase
{
    public function testEveryPackHoldsTheBankOfItsName(): void
    {
        self::assertSame(Bank::ClaudeArchitect, Pack::ClaudeArchitect->bank());
        self::assertSame(Bank::ClaudeDeveloper, Pack::ClaudeDeveloper->bank());
        self::assertSame(Bank::Private, Pack::Private->bank());
    }

    public function testOnlyThePrivatePacksSkipATextOfAnEarlierPack(): void
    {
        self::assertFalse(Pack::ClaudeArchitect->skipsEarlierDuplicates());
        self::assertFalse(Pack::ClaudeDeveloper->skipsEarlierDuplicates());
        self::assertTrue(Pack::Private->skipsEarlierDuplicates());
    }

    public function testPublicPackHasItsOwnFolderAndThePrivatePacksShareThePrivateOne(): void
    {
        $folders = new BankFolders('/banks', '/banks-private');

        self::assertSame('/banks/claude-architect', Pack::ClaudeArchitect->directory($folders));
        self::assertSame('/banks/claude-developer', Pack::ClaudeDeveloper->directory($folders));
        self::assertSame('/banks-private', Pack::Private->directory($folders));
    }

    public function testAPublicPackHoldsOneCertificationAndThePrivatePacksTakeAny(): void
    {
        self::assertSame(Certification::ClaudeArchitect, Pack::ClaudeArchitect->certification());
        self::assertSame(Certification::ClaudeDeveloper, Pack::ClaudeDeveloper->certification());
        self::assertNull(Pack::Private->certification());
    }

    public function testThePublicPacksAreThePacksOfACertificationInImportOrder(): void
    {
        self::assertSame([Pack::ClaudeArchitect, Pack::ClaudeDeveloper], Pack::publicPacks());
    }

    public function testEveryPackHasABankOfTheSameValue(): void
    {
        foreach (Pack::cases() as $pack) {
            self::assertSame($pack->value, $pack->bank()->value);
        }
    }
}
