<?php

declare(strict_types=1);

namespace App\Tests\Deploy;

use PHPUnit\Framework\TestCase;

/** tools/blocking-deletions: the deletions of an rsync dry run that stop bin/deploy without --allow-deleting. */
final class BlockingDeletionsTest extends TestCase
{
    private const string SCRIPT = __DIR__ . '/../../tools/blocking-deletions';

    private const string DEPLOY = __DIR__ . '/../../bin/deploy';

    public function testOldAssetFilesDoNotBlock(): void
    {
        $output = $this->filter([
            '>f+++++++++ app/public/assets/styles/app-3f9a1c2.css',
            '*deleting   app/public/assets/styles/app-1b2c3d4.css',
            '*deleting   app/public/assets/vendor/',
            '.d..t...... app/public/assets/',
        ]);

        self::assertSame('', $output);
    }

    public function testEveryOtherDeletionBlocks(): void
    {
        $output = $this->filter([
            '*deleting   app/src/Old.php',
            '*deleting   app/public/assets.txt',
            '*deleting   app/public/index.php',
            '*deleting   bin/frankenphp.old',
            '*deleting   app/public/assets/app-1b2c3d4.css',
        ]);

        $expected = "*deleting   app/src/Old.php\n*deleting   app/public/assets.txt\n*deleting   app/public/index.php\n*deleting   bin/frankenphp.old\n";
        self::assertSame($expected, $output);
    }

    public function testNoDeletionPrintsNothing(): void
    {
        self::assertSame('', $this->filter(['>f+++++++++ app/src/New.php']));
    }

    public function testAGrepErrorFailsTheScript(): void
    {
        $descriptors = [0 => ['file', '/', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open([self::SCRIPT], $descriptors, $pipes);
        self::assertIsResource($process);
        $output = (string)stream_get_contents($pipes[1]);
        $stderr = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        self::assertSame('', $output);
        self::assertGreaterThanOrEqual(2, $exit, $stderr);
    }

    public function testDeployStopsOnTheFilteredDeletionsOnly(): void
    {
        $deploy = (string)file_get_contents(self::DEPLOY);

        self::assertStringContainsString('"$PROJECT_DIR/tools/blocking-deletions"', $deploy);
        self::assertStringContainsString('if [ "0" != "$blocking_count" ] && [ "$ALLOW_DELETING" = "no" ]; then', $deploy);
    }

    /**
     * @param list<string> $lines the itemized lines of an rsync dry run
     */
    private function filter(array $lines): string
    {
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open([self::SCRIPT], $descriptors, $pipes);
        self::assertIsResource($process);
        $input = implode("\n", $lines);
        fwrite($pipes[0], "{$input}\n");
        fclose($pipes[0]);
        $result = (string)stream_get_contents($pipes[1]);
        $stderr = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        self::assertSame(0, $exit, $stderr);

        return $result;
    }
}
