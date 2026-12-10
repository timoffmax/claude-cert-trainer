<?php

declare(strict_types=1);

namespace App\Tests\Deploy;

use App\Tests\TempDirectoryTrait;
use PHPUnit\Framework\TestCase;

/** tools/next-version: the tag of the next release, from the latest vX.Y.Z tag and the commit messages since it. */
final class NextVersionTest extends TestCase
{
    use TempDirectoryTrait;

    private const string SCRIPT = __DIR__ . '/../../tools/next-version';

    private string $repository;

    protected function setUp(): void
    {
        $this->repository = $this->createTempDirectory('next-version');
        $this->git('init', '-q', '-b', 'main');
        $this->git('config', 'user.email', 'test@example.com');
        $this->git('config', 'user.name', 'Test');
        $this->git('config', 'commit.gpgsign', 'false');
        $this->git('config', 'tag.gpgsign', 'false');
        $this->git('config', 'core.hooksPath', '/dev/null');
        $this->commit('First commit');
    }

    protected function tearDown(): void
    {
        $this->removeTempDirectory($this->repository);
    }

    public function testTheFirstReleaseIsOneZeroZero(): void
    {
        self::assertSame('v1.0.0', $this->nextVersion());
    }

    public function testAPushRaisesThePatch(): void
    {
        $this->git('tag', 'v1.0.0');
        $this->commit('Fix a typo');

        self::assertSame('v1.0.1', $this->nextVersion());
    }

    public function testAMinorMarkRaisesTheMinorAndResetsThePatch(): void
    {
        $this->git('tag', 'v1.2.3');
        $this->commit("Add a page\n\n[Minor]");
        $this->commit('Fix a typo');

        self::assertSame('v1.3.0', $this->nextVersion());
    }

    public function testAMajorMarkWinsOverAMinorMark(): void
    {
        $this->git('tag', 'v1.2.3');
        $this->commit("Add a page\n\n[minor]");
        $this->commit("Drop the old API\n\n[major]");

        self::assertSame('v2.0.0', $this->nextVersion());
    }

    public function testAMarkBeforeTheLatestTagCountsNoMore(): void
    {
        $this->commit("Add a page\n\n[minor]");
        $this->git('tag', 'v1.1.0');
        $this->commit('Fix a typo');

        self::assertSame('v1.1.1', $this->nextVersion());
    }

    public function testATaggedHeadGetsNoNewVersion(): void
    {
        $this->git('tag', 'v1.0.0');

        self::assertSame('', $this->nextVersion());
    }

    public function testATagThatIsNoVersionIsIgnored(): void
    {
        $this->git('tag', 'v1.0.0');
        $this->commit('Fix a typo');
        $this->git('tag', 'nightly');

        self::assertSame('v1.0.1', $this->nextVersion());
    }

    public function testAMarkInsideALineCountsNot(): void
    {
        $this->git('tag', 'v1.0.0');
        $this->commit('Explain the [major] mark');

        self::assertSame('v1.0.1', $this->nextVersion());
    }

    public function testAPreReleaseTagIsIgnored(): void
    {
        $this->git('tag', 'v1.0.0');
        $this->commit('Fix a typo');
        $this->git('tag', 'v2.0.0-rc.1');

        self::assertSame('v1.0.1', $this->nextVersion());
    }

    public function testAnOlderCommitUnderANewerReleaseGetsNoNewVersion(): void
    {
        $this->git('tag', 'v1.0.0');
        $this->commit("Add a page\n\n[minor]");
        $this->git('branch', 'older');
        $this->commit('Fix a typo');
        $this->git('tag', 'v1.0.1');
        $this->git('checkout', '-q', 'older');

        self::assertSame('', $this->nextVersion());
    }

    public function testATagWithALeadingZeroIsIgnored(): void
    {
        $this->git('tag', 'v1.0.0');
        $this->commit('Fix a typo');
        $this->git('tag', 'v1.08.0');
        $this->commit("Add a page\n\n[minor]");

        self::assertSame('v1.1.0', $this->nextVersion());
    }

    public function testATagWithAHugeNumberIsIgnored(): void
    {
        $this->git('tag', 'v1.0.0');
        $this->commit('Fix a typo');
        $this->git('tag', 'v1.0.99999999999999999999');
        $this->commit('Fix another typo');

        self::assertSame('v1.0.1', $this->nextVersion());
    }

    public function testANextTagPastNineDigitsStopsTheScript(): void
    {
        $this->git('tag', 'v1.0.999999999');
        $this->commit('Fix a typo');
        $script = escapeshellarg((string)realpath(self::SCRIPT));
        $directory = escapeshellarg($this->repository);

        exec("cd {$directory} && {$script} 2>&1", $output, $exitCode);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('v1.0.1000000000 has a part of more than 9 digits', implode("\n", $output));
    }

    private function commit(string $message): void
    {
        $this->git('commit', '-q', '--allow-empty', '-m', $message);
    }

    private function git(string ...$arguments): void
    {
        $command = array_map(escapeshellarg(...), ['git', '-C', $this->repository, ...$arguments]);
        exec(implode(' ', $command) . ' 2>&1', $output, $exitCode);
        self::assertSame(0, $exitCode, implode("\n", $output));
    }

    private function nextVersion(): string
    {
        $script = escapeshellarg((string)realpath(self::SCRIPT));
        $directory = escapeshellarg($this->repository);
        $errorFile = "{$this->repository}/.git/next-version.stderr";
        $errors = escapeshellarg($errorFile);
        exec("cd {$directory} && {$script} 2>{$errors}", $output, $exitCode);
        $errorText = (string)file_get_contents($errorFile);
        unlink($errorFile);
        self::assertSame(0, $exitCode, $errorText);

        return implode("\n", $output);
    }
}
