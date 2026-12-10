<?php

declare(strict_types=1);

namespace App\Tests;

use App\Bank\BankFolders;
use App\Enum\Pack;

/**
 * Builds temp bank folders for the answer check tests: every public pack with a SOURCE file, the categories fixture
 * "tool-design-mcp.yml" in the claude-architect pack, and the private pack folder "mine" with the choices fixture. The class also uses TempDirectoryTrait.
 */
trait BankFixtureTrait
{
    private const string BANK_FIXTURES = __DIR__ . '/Fixtures/banks';

    private function createFixtureBanks(): BankFolders
    {
        $public = $this->createTempDirectory('banks');
        $private = $this->createTempDirectory('private');

        foreach (Pack::cases() as $pack) {
            if (Pack::Private !== $pack) {
                mkdir("{$public}/{$pack->value}");
                file_put_contents("{$public}/{$pack->value}/SOURCE", "version 1\n");
            }
        }

        copy(self::BANK_FIXTURES . '/categories/tool-design-mcp.yml', "{$public}/claude-architect/tool-design-mcp.yml");
        mkdir("{$public}/checks");
        mkdir("{$private}/mine");
        file_put_contents("{$private}/mine/SOURCE", "version 3\nformat choices-json\n");
        copy(self::BANK_FIXTURES . '/choices/tool-design-mcp.json', "{$private}/mine/tool-design-mcp.json");

        return new BankFolders($public, $private);
    }

    private function removeFixtureBanks(BankFolders $folders): void
    {
        $this->removeTempDirectory($folders->publicDirectory);
        $this->removeTempDirectory($folders->privateDirectory);
    }
}
