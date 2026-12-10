<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Attempt;
use App\Entity\User;
use App\Enum\AttemptMode;
use App\Enum\AttemptStatus;
use App\Enum\Certification;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class AttemptDeadlineTest extends TestCase
{
    private const string STARTED_AT = '2026-12-07 10:00:00';

    private const string DEADLINE = '2026-12-07 12:00:00';

    /**
     * @return iterable<string, array{string, bool, bool, int}>
     */
    public static function moments(): iterable
    {
        yield 'start' => [self::STARTED_AT, false, false, 7200];
        yield 'one second before the deadline' => ['2026-12-07 11:59:59', false, false, 1];
        yield 'half a second before the deadline' => ['2026-12-07 11:59:59.5', false, false, 1];
        yield 'at the deadline' => [self::DEADLINE, true, false, 0];
        yield 'last second of the grace' => ['2026-12-07 12:00:05', true, false, 0];
        yield 'a microsecond after the grace' => ['2026-12-07 12:00:05.000001', true, true, 0];
        yield 'an hour later' => ['2026-12-07 13:00:00', true, true, 0];
    }

    #[DataProvider('moments')]
    public function testDeadlineEdges(string $moment, bool $isExpired, bool $isLate, int $secondsLeft): void
    {
        $attempt = $this->timedAttempt();
        $clock = new MockClock(self::STARTED_AT);
        $clock->modify($moment);
        $now = $clock->now();

        self::assertSame($isExpired, $attempt->isExpiredAt($now));
        self::assertSame($isLate, $attempt->isLateAt($now));
        self::assertSame($secondsLeft, $attempt->secondsLeftAt($now));
    }

    public function testClosedTimedAttemptTellsTheTimeUsedAndAllowed(): void
    {
        $attempt = $this->timedAttempt();
        $clock = new MockClock(self::STARTED_AT);

        self::assertNull($attempt->secondsUsed());
        $clock->modify('2026-12-07 11:02:41');
        $attempt->close(AttemptStatus::Finished, $clock->now());

        self::assertSame(3761, $attempt->secondsUsed());
        self::assertSame(7200, $attempt->secondsAllowed());
    }

    public function testUntimedAttemptHasNoTimeAllowed(): void
    {
        $clock = new MockClock(self::STARTED_AT);
        $attempt = new Attempt($this->user(), AttemptMode::Exam, Certification::ClaudeArchitect, [1], 1, $clock->now(), null);

        self::assertNull($attempt->secondsAllowed());
    }

    public function testUntimedAttemptNeverExpires(): void
    {
        $clock = new MockClock(self::STARTED_AT);
        $attempt = new Attempt($this->user(), AttemptMode::Exam, Certification::ClaudeArchitect, [1], 1, $clock->now(), null);
        $clock->modify('+10 years');

        self::assertFalse($attempt->isExpiredAt($clock->now()));
        self::assertFalse($attempt->isLateAt($clock->now()));
        self::assertNull($attempt->secondsLeftAt($clock->now()));
    }

    public function testClosedAttemptIsNoLongerExpired(): void
    {
        $attempt = $this->timedAttempt();
        $clock = new MockClock('2026-12-07 12:30:00');

        $attempt->close(AttemptStatus::Expired, $clock->now());

        self::assertFalse($attempt->isExpiredAt($clock->now()));
    }

    private function timedAttempt(): Attempt
    {
        return new Attempt(
            $this->user(),
            AttemptMode::TimedExam,
            Certification::ClaudeArchitect,
            [1, 2],
            1,
            new DateTimeImmutable(self::STARTED_AT),
            new DateTimeImmutable(self::DEADLINE),
        );
    }

    private function user(): User
    {
        return new User('tester', 'hash', mustChangePassword: false, createdAt: new DateTimeImmutable(self::STARTED_AT));
    }
}
