<?php

declare(strict_types=1);

namespace App\Tests\Js;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Runs assets/js/menus.js under Node with a fake page of two menus; skipped when no node binary is on the PATH. */
final class MenuScriptTest extends TestCase
{
    private const string SCRIPT = __DIR__ . '/../../assets/js/menus.js';

    private const string HARNESS = __DIR__ . '/menus-harness.js';

    protected function setUp(): void
    {
        exec('command -v node', $output, $exitCode);

        if (0 !== $exitCode) {
            self::markTestSkipped('No node binary on the PATH.');
        }
    }

    /**
     * @param array{open: list<string>, focused: ?string} $expected
     */
    #[DataProvider('steps')]
    public function testMenuCloses(string $steps, array $expected): void
    {
        self::assertSame($expected, $this->runScript($steps));
    }

    /**
     * @return iterable<string, array{string, array{open: list<string>, focused: ?string}}>
     */
    public static function steps(): iterable
    {
        yield 'a press inside keeps it open' => ['open-a,press-a', ['open' => ['a'], 'focused' => null]];
        yield 'a press outside closes it' => ['open-a,press-outside', ['open' => [], 'focused' => null]];
        yield 'a press on another menu closes it' => ['open-a,press-b', ['open' => [], 'focused' => null]];
        yield 'opening another menu closes it' => ['open-a,open-b', ['open' => ['b'], 'focused' => null]];
        yield 'escape inside closes it and focuses its summary' => ['open-b,escape-b', ['open' => [], 'focused' => 'b']];
        yield 'escape outside keeps it open and moves no focus' => ['open-b,escape-outside', ['open' => ['b'], 'focused' => null]];
        yield 'escape in another menu keeps it open' => ['open-b,escape-a', ['open' => ['b'], 'focused' => null]];
        yield 'escape with no open menu moves no focus' => ['escape-outside', ['open' => [], 'focused' => null]];
        yield 'escape with the focus on the body closes it and focuses its summary' => ['open-a,escape-body', ['open' => [], 'focused' => 'a']];
        yield 'escape with no focused element closes it and focuses its summary' => ['open-b,escape-none', ['open' => [], 'focused' => 'b']];
        yield 'escape on the body with no open menu moves no focus' => ['escape-body', ['open' => [], 'focused' => null]];
    }

    /**
     * @return array<mixed>
     */
    private function runScript(string $steps): array
    {
        $arguments = array_map('escapeshellarg', [self::HARNESS, self::SCRIPT, $steps]);
        $joined = implode(' ', $arguments);
        $command = "node {$joined}";
        exec($command, $output, $exitCode);
        self::assertSame(0, $exitCode, implode("\n", $output));

        $result = json_decode(implode('', $output), associative: true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($result);

        return $result;
    }
}
