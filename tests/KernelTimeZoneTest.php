<?php

declare(strict_types=1);

namespace App\Tests;

use App\Kernel;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class KernelTimeZoneTest extends KernelTestCase
{
    private const string HOST_TIME_ZONE = 'Europe/Kyiv';

    private const string UTC = 'UTC';

    private string $previousTimeZone;

    protected function setUp(): void
    {
        $this->previousTimeZone = date_default_timezone_get();
        date_default_timezone_set(self::HOST_TIME_ZONE);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        date_default_timezone_set($this->previousTimeZone);
    }

    public function testBootForcesUtcOverTheHostTimeZone(): void
    {
        self::bootKernel();

        self::assertSame(self::UTC, date_default_timezone_get());
        $now = self::getContainer()->get(ClockInterface::class)->now();
        self::assertSame(self::UTC, $now->getTimezone()->getName());
        self::assertSame('+00:00', new DateTimeImmutable()->format('P'));
    }

    public function testConsoleRunsInUtc(): void
    {
        $kernel = new Kernel('test', debug: false);
        $application = new Application($kernel);
        $tester = new CommandTester($application->find('debug:container'));

        $tester->execute(['--parameter' => 'kernel.environment']);

        self::assertSame(self::UTC, date_default_timezone_get());
        $kernel->shutdown();
    }
}
