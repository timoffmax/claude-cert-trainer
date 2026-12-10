<?php

declare(strict_types=1);

namespace App\Tests\Js;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Runs assets/js/timer.js under Node with fake clocks and a fake page; skipped when no node binary is on the PATH. */
final class TimerScriptTest extends TestCase
{
    private const string SCRIPT = __DIR__ . '/../../assets/js/timer.js';

    private const string HARNESS = __DIR__ . '/timer-harness.js';

    private const int HOUR_MS = 3600000;

    private const int MINUTE_MS = 60000;

    protected function setUp(): void
    {
        exec('command -v node', $output, $exitCode);

        if (0 !== $exitCode) {
            self::markTestSkipped('No node binary on the PATH.');
        }
    }

    #[DataProvider('wakeEvents')]
    public function testASleepPastTheDeadlinePostsFinishWhenThePageShowsAgain(string $event, bool $isHidden): void
    {
        // A system sleep: the wall clock moves two hours, the awake clock does not.
        $result = $this->runTimer(5400, self::HOUR_MS * 2, 0, $event, $isHidden);

        self::assertSame(['shown' => '0:00', 'submitCount' => 1], $result);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function wakeEvents(): iterable
    {
        yield 'visibilitychange after a hidden sleep' => ['visibilitychange', true];
        yield 'pageshow' => ['pageshow', false];
    }

    public function testASleepBeforeTheDeadlineShowsTheTimeLeftAfterIt(): void
    {
        $result = $this->runTimer(5400, self::MINUTE_MS * 30, 0, 'visibilitychange', isHidden: true);

        self::assertSame(['shown' => '60:00', 'submitCount' => 0], $result);
    }

    public function testAForwardClockStepOnAVisiblePageDoesNotEndTheExam(): void
    {
        // 40 minutes left, then NTP moves the system clock 45 minutes ahead within one second.
        $result = $this->runTimer(2400, self::MINUTE_MS * 45, 1000, 'tick', isHidden: false);

        self::assertSame(['shown' => '39:59', 'submitCount' => 0], $result);
    }

    public function testCountsDownWhileAwake(): void
    {
        $result = $this->runTimer(5400, self::MINUTE_MS, self::MINUTE_MS, 'tick', isHidden: false);

        self::assertSame(['shown' => '89:00', 'submitCount' => 0], $result);
    }

    /**
     * @return array{shown: string, submitCount: int}
     */
    private function runTimer(int $secondsLeft, int $wallStepMs, int $monotonicStepMs, string $event, bool $isHidden): array
    {
        $hidden = $isHidden ? '1' : '0';
        $arguments = array_map('escapeshellarg', [self::HARNESS, self::SCRIPT, (string)$secondsLeft, (string)$wallStepMs, (string)$monotonicStepMs, $event, $hidden]);
        $command = 'node ' . implode(' ', $arguments);
        exec($command, $output, $exitCode);
        self::assertSame(0, $exitCode, implode("\n", $output));

        $result = json_decode(implode('', $output), associative: true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        self::assertSame(['shown', 'submitCount'], array_keys($result));
        self::assertIsString($result['shown']);
        self::assertIsInt($result['submitCount']);

        return ['shown' => $result['shown'], 'submitCount' => $result['submitCount']];
    }
}
