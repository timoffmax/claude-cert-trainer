<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Tests\MigratedDatabaseTrait;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;

final class SchemaTest extends KernelTestCase
{
    use MigratedDatabaseTrait;

    public function testMigrationsMatchTheMapping(): void
    {
        $kernel = self::bootKernel();
        $this->resetDatabase($kernel);
        $application = new Application($kernel);
        $application->setAutoExit(boolean: false);
        // ApplicationTester dispatches the console events, so the migrations bundle hides its own version table.
        $tester = new ApplicationTester($application);

        $exitCode = $tester->run(['command' => 'doctrine:schema:validate']);

        self::assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());
        self::assertStringContainsString('in sync with the mapping files', $tester->getDisplay());
    }

    public function testForeignKeysAreEnforced(): void
    {
        $kernel = self::bootKernel();
        $connection = $this->resetDatabase($kernel);

        $this->expectException(ForeignKeyConstraintViolationException::class);

        $connection->executeStatement(
            "INSERT INTO question_fix (status, correct_keys, based_on_hash, updated_at, question_id) VALUES ('disputed', '[]', 'x', '2026-01-01 00:00:00', 999)",
        );
    }
}
