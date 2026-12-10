<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use Doctrine\DBAL\Connection;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Runs the migrations up or down to a version on the kernel's database, for the migration tests.
 */
trait MigrationRunnerTrait
{
    private function migrate(KernelInterface $kernel, string $version): void
    {
        $application = new Application($kernel);
        $tester = new CommandTester($application->find('doctrine:migrations:migrate'));
        $exitCode = $tester->execute(['version' => $version], ['interactive' => false]);

        if (Command::SUCCESS !== $exitCode) {
            throw new RuntimeException("The migrations failed:\n{$tester->getDisplay()}");
        }
    }

    private function connection(KernelInterface $kernel): Connection
    {
        return $kernel->getContainer()->get('doctrine.dbal.default_connection');
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function withoutColumn(array $rows, string $column): array
    {
        return array_map(static function (array $row) use ($column): array {
            unset($row[$column]);

            return $row;
        }, $rows);
    }
}
