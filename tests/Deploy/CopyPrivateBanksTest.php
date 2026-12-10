<?php

declare(strict_types=1);

namespace App\Tests\Deploy;

use App\Tests\TempDirectoryTrait;
use PHPUnit\Framework\TestCase;

final class CopyPrivateBanksTest extends TestCase
{
    use TempDirectoryTrait;

    private const string SCRIPT = __DIR__ . '/../../deploy/copy-private-banks';

    private const string DEPLOY = __DIR__ . '/../../bin/deploy';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = $this->createTempDirectory('copy-private');
        mkdir("{$this->directory}/project");
        mkdir("{$this->directory}/build");
    }

    protected function tearDown(): void
    {
        $this->removeTempDirectory($this->directory);
    }

    public function testCopiesThePrivatePacksIntoTheBuildAndReplacesAnOldCopy(): void
    {
        mkdir("{$this->directory}/project/banks-private/mine", recursive: true);
        file_put_contents("{$this->directory}/project/banks-private/mine/SOURCE", "version 1\n");
        mkdir("{$this->directory}/build/banks-private/old", recursive: true);
        file_put_contents("{$this->directory}/build/banks-private/old/SOURCE", "version 0\n");

        $run = $this->runScript();

        self::assertSame(0, $run['exit'], $run['output']);
        self::assertSame("version 1\n", file_get_contents("{$this->directory}/build/banks-private/mine/SOURCE"));
        self::assertDirectoryDoesNotExist("{$this->directory}/build/banks-private/old");
        self::assertStringContainsString('copied the private packs', $run['output']);
    }

    public function testWithoutAPrivateFolderTheBuildGetsNone(): void
    {
        $run = $this->runScript();

        self::assertSame(0, $run['exit'], $run['output']);
        self::assertDirectoryDoesNotExist("{$this->directory}/build/banks-private");
        self::assertStringContainsString('no banks-private/ folder', $run['output']);
    }

    public function testNeedsBothFolders(): void
    {
        exec(escapeshellarg(self::SCRIPT) . ' 2>&1', $output, $exit);

        self::assertSame(2, $exit);
    }

    public function testDeployCopiesThePrivatePacksAfterTheArchive(): void
    {
        $deploy = (string)file_get_contents(self::DEPLOY);
        $archive = strpos($deploy, 'git -C "$PROJECT_DIR" archive');
        $copy = strpos($deploy, '"$PROJECT_DIR/deploy/copy-private-banks" "$PROJECT_DIR" "$APP_BUILD"');
        $composer = strpos($deploy, '"$PROJECT_DIR/tools/composer" install');

        self::assertIsInt($archive);
        self::assertIsInt($copy);
        self::assertIsInt($composer);
        self::assertGreaterThan($archive, $copy);
        self::assertLessThan($composer, $copy);
    }

    public function testGitIgnoresThePrivateFolder(): void
    {
        $gitignore = (string)file_get_contents(__DIR__ . '/../../.gitignore');

        self::assertMatchesRegularExpression('#^/banks-private/$#m', $gitignore);
    }

    /**
     * @return array{exit: int, output: string}
     */
    private function runScript(): array
    {
        $command = escapeshellarg(self::SCRIPT) . ' ' . escapeshellarg("{$this->directory}/project") . ' ' . escapeshellarg("{$this->directory}/build") . ' 2>&1';
        exec($command, $output, $exit);

        return ['exit' => $exit, 'output' => implode("\n", $output)];
    }
}
