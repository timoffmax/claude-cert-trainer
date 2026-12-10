<?php

declare(strict_types=1);

namespace App\Tests\Js;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Runs assets/js/theme.js under Node with a fake page and storage; skipped when no node binary is on the PATH. */
final class ThemeScriptTest extends TestCase
{
    private const string SCRIPT = __DIR__ . '/../../assets/js/theme.js';

    private const string HARNESS = __DIR__ . '/theme-harness.js';

    private const string NOTHING_STORED = '-';

    private const string BLOCKED_STORAGE = 'blocked';

    private const string NO_PRESS = '-';

    protected function setUp(): void
    {
        exec('command -v node', $output, $exitCode);

        if (0 !== $exitCode) {
            self::markTestSkipped('No node binary on the PATH.');
        }
    }

    public function testWithoutAStoredChoiceThePageFollowsTheSystem(): void
    {
        $result = $this->runScript(self::NOTHING_STORED, self::NO_PRESS);

        self::assertNull($result['themeBeforeReady']);
        self::assertNull($result['theme']);
        self::assertSame(['system'], $result['pressed']);
        self::assertSame(2, $result['unpressed']);
    }

    #[DataProvider('storedChoices')]
    public function testAStoredChoiceIsSetBeforeTheDomIsReady(string $stored): void
    {
        $result = $this->runScript($stored, self::NO_PRESS);

        self::assertSame($stored, $result['themeBeforeReady']);
        self::assertSame($stored, $result['theme']);
        self::assertSame([$stored], $result['pressed']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function storedChoices(): iterable
    {
        yield 'light' => ['light'];
        yield 'dark' => ['dark'];
    }

    public function testAnUnknownStoredValueFollowsTheSystem(): void
    {
        $result = $this->runScript('purple', self::NO_PRESS);

        self::assertNull($result['themeBeforeReady']);
        self::assertSame(['system'], $result['pressed']);
    }

    public function testTheSwitchIsShownOnlyOnceTheDomIsReady(): void
    {
        $result = $this->runScript(self::NOTHING_STORED, self::NO_PRESS);

        self::assertTrue($result['wasHiddenBeforeReady']);
        self::assertFalse($result['hidden']);
    }

    /**
     * @param array{theme: ?string, stored: ?string, pressed: list<string>} $expected
     */
    #[DataProvider('presses')]
    public function testAPressSetsAndStoresThatChoice(string $presses, array $expected): void
    {
        $result = $this->runScript(self::NOTHING_STORED, $presses);

        self::assertSame($expected, ['theme' => $result['theme'], 'stored' => $result['stored'], 'pressed' => $result['pressed']]);
    }

    /**
     * @return iterable<string, array{string, array{theme: ?string, stored: ?string, pressed: list<string>}}>
     */
    public static function presses(): iterable
    {
        yield 'light' => ['light', ['theme' => 'light', 'stored' => 'light', 'pressed' => ['light']]];
        yield 'dark' => ['dark', ['theme' => 'dark', 'stored' => 'dark', 'pressed' => ['dark']]];
        yield 'dark, then system' => ['dark,system', ['theme' => null, 'stored' => null, 'pressed' => ['system']]];
    }

    public function testTheRootIsMarkedLoadingUntilTheWindowLoadEvent(): void
    {
        $result = $this->runScript(self::NOTHING_STORED, self::NO_PRESS);

        self::assertTrue($result['loadingBeforeReady']);
        self::assertTrue($result['loadingAfterReady']);
        self::assertFalse($result['loadingAfterLoad']);
    }

    public function testBlockedStorageStillSwitchesTheTheme(): void
    {
        $result = $this->runScript(self::BLOCKED_STORAGE, 'dark');

        self::assertNull($result['themeBeforeReady']);
        self::assertSame('dark', $result['theme']);
        self::assertSame(['dark'], $result['pressed']);
        self::assertFalse($result['hidden']);
    }

    /**
     * @return array<mixed>
     */
    private function runScript(string $stored, string $presses): array
    {
        $arguments = array_map('escapeshellarg', [self::HARNESS, self::SCRIPT, $stored, $presses]);
        $joined = implode(' ', $arguments);
        $command = "node {$joined}";
        exec($command, $output, $exitCode);
        self::assertSame(0, $exitCode, implode("\n", $output));

        $result = json_decode(implode('', $output), associative: true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($result);

        return $result;
    }
}
