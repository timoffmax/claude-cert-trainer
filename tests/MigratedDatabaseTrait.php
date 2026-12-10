<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\DBAL\Connection;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Runs the real migrations once per test run on the temp SQLite file, then empties every table before each test (the
 * migrated admin account too: tests store their own accounts, UserFactoryTrait).
 */
trait MigratedDatabaseTrait
{
    /** Children first, so that the foreign keys allow each DELETE. */
    private const array TABLES = ['roadmap_tick', 'attempt_item', 'attempt', 'question_fix', 'question_check', 'bank_import', 'question', 'app_user'];

    private static bool $isMigrated = false;

    private function resetDatabase(KernelInterface $kernel): Connection
    {
        if (false === self::$isMigrated) {
            $application = new Application($kernel);
            $tester = new CommandTester($application->find('doctrine:migrations:migrate'));
            $exitCode = $tester->execute([], ['interactive' => false]);

            if (Command::SUCCESS !== $exitCode) {
                throw new RuntimeException("The migrations failed:\n{$tester->getDisplay()}");
            }

            self::$isMigrated = true;
        }

        $connection = $kernel->getContainer()->get('doctrine.dbal.default_connection');

        foreach (self::TABLES as $table) {
            $connection->executeStatement("DELETE FROM {$table}");
        }

        return $connection;
    }
}
