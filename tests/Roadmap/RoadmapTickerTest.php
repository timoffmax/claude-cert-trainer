<?php

declare(strict_types=1);

namespace App\Tests\Roadmap;

use App\Entity\RoadmapTick;
use App\Entity\User;
use App\Enum\Certification;
use App\Repository\RoadmapTickRepository;
use App\Roadmap\RoadmapTicker;
use App\Tests\DatabaseReadTrait;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\UserFactoryTrait;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class RoadmapTickerTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use DatabaseReadTrait;
    use MigratedDatabaseTrait;
    use UserFactoryTrait;

    private const string FIRST_TIME = '2026-12-10 09:00:00';

    private const string LATER_TIME = '2026-12-11 18:30:00';

    private const string ITEM = 'core-first';

    private const string OTHER_ITEM = 'core-second';

    private const string OTHER_USERNAME = 'other';

    private Connection $connection;

    private RoadmapTicker $ticker;

    private RoadmapTickRepository $repository;

    private User $user;

    private User $otherUser;

    protected function setUp(): void
    {
        self::mockTime(self::FIRST_TIME);
        $this->connection = $this->resetDatabase(self::bootKernel());
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->ticker = self::getContainer()->get(RoadmapTicker::class);
        $this->repository = self::getContainer()->get(RoadmapTickRepository::class);
        $this->user = $this->testUser($entityManager);
        $this->otherUser = $this->testUser($entityManager, self::OTHER_USERNAME);
    }

    public function testTickStoresTheMarkOfTheUserWithTheTimeOfTheClock(): void
    {
        $this->ticker->tick($this->user, Certification::ClaudeArchitect, self::ITEM, isDone: true);

        $tick = $this->repository->findOneBy(['itemKey' => self::ITEM]);
        self::assertInstanceOf(RoadmapTick::class, $tick);
        self::assertNotNull($tick->getId());
        self::assertSame($this->user->getId(), $tick->getUser()->getId());
        self::assertSame([Certification::ClaudeArchitect, self::ITEM], [$tick->getCertification(), $tick->getItemKey()]);
        self::assertEquals(new DateTimeImmutable(self::FIRST_TIME), $tick->getDoneAt());
    }

    public function testEntityHoldsTheMarkItIsMadeWith(): void
    {
        $doneAt = new DateTimeImmutable(self::LATER_TIME);

        $tick = new RoadmapTick($this->user, Certification::ClaudeDeveloper, self::OTHER_ITEM, $doneAt);

        self::assertNull($tick->getId());
        self::assertSame([$this->user, Certification::ClaudeDeveloper, self::OTHER_ITEM, $doneAt], [$tick->getUser(), $tick->getCertification(), $tick->getItemKey(), $tick->getDoneAt()]);
    }

    public function testSecondTickKeepsTheOneRowAndItsTime(): void
    {
        $this->ticker->tick($this->user, Certification::ClaudeArchitect, self::ITEM, isDone: true);
        self::mockTime(self::LATER_TIME);

        $this->ticker->tick($this->user, Certification::ClaudeArchitect, self::ITEM, isDone: true);

        self::assertSame(1, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM roadmap_tick'));
        self::assertSame(self::FIRST_TIME, $this->fetchNullableString($this->connection, 'SELECT done_at FROM roadmap_tick'));
        self::assertSame([self::ITEM], $this->repository->findDoneKeys($this->user, Certification::ClaudeArchitect));
    }

    public function testTickAfterTheRefusedSecondOneStillWrites(): void
    {
        $this->ticker->tick($this->user, Certification::ClaudeArchitect, self::ITEM, isDone: true);
        $this->ticker->tick($this->user, Certification::ClaudeArchitect, self::ITEM, isDone: true);

        $this->ticker->tick($this->user, Certification::ClaudeArchitect, self::OTHER_ITEM, isDone: true);

        self::assertSame([self::ITEM, self::OTHER_ITEM], $this->repository->findDoneKeys($this->user, Certification::ClaudeArchitect));
    }

    public function testUntickDeletesOnlyTheMarkOfThatUserCertificationAndItem(): void
    {
        $this->ticker->tick($this->user, Certification::ClaudeArchitect, self::ITEM, isDone: true);
        $this->ticker->tick($this->user, Certification::ClaudeArchitect, self::OTHER_ITEM, isDone: true);
        $this->ticker->tick($this->user, Certification::ClaudeDeveloper, self::ITEM, isDone: true);
        $this->ticker->tick($this->otherUser, Certification::ClaudeArchitect, self::ITEM, isDone: true);

        $this->ticker->tick($this->user, Certification::ClaudeArchitect, self::ITEM, isDone: false);

        self::assertSame([self::OTHER_ITEM], $this->repository->findDoneKeys($this->user, Certification::ClaudeArchitect));
        self::assertSame([self::ITEM], $this->repository->findDoneKeys($this->user, Certification::ClaudeDeveloper));
        self::assertSame([self::ITEM], $this->repository->findDoneKeys($this->otherUser, Certification::ClaudeArchitect));
        self::assertSame([], $this->repository->findDoneKeys($this->otherUser, Certification::ClaudeDeveloper));
    }

    public function testUntickWithoutAMarkChangesNothing(): void
    {
        $this->ticker->tick($this->otherUser, Certification::ClaudeArchitect, self::ITEM, isDone: true);

        $this->ticker->tick($this->user, Certification::ClaudeArchitect, self::ITEM, isDone: false);

        self::assertSame(1, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM roadmap_tick'));
    }
}
