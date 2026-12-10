<?php

declare(strict_types=1);

namespace App\Tests\Deploy;

use App\Tests\TempDirectoryTrait;
use PHPUnit\Framework\TestCase;

final class EnsureRunningTest extends TestCase
{
    use TempDirectoryTrait;

    private const string SCRIPT = __DIR__ . '/../../deploy/ensure-running';

    private const array UNITS = ['claude-cert-trainer.service', 'claude-cert-trainer-backup.service', 'claude-cert-trainer-backup.timer'];

    /** Answers like systemctl: every unit loaded and enabled, the main unit in MAIN_STATE, the rest active. */
    private const string FAKE_SYSTEMCTL = <<<'SH'
        #!/bin/sh
        echo "$*" >> "$CALLS"
        case "$1" in
          show) echo loaded ;;
          is-enabled) echo enabled ;;
          is-active) if [ "$2" = "claude-cert-trainer.service" ]; then echo "$MAIN_STATE"; else echo active; fi ;;
        esac
        SH;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = $this->createTempDirectory('ensure');
        mkdir("{$this->directory}/app/log", recursive: true);
        mkdir("{$this->directory}/systemd");
        mkdir("{$this->directory}/bin");
        touch("{$this->directory}/app/enabled");
        file_put_contents("{$this->directory}/bin/systemctl", self::FAKE_SYSTEMCTL . "\n");
        chmod("{$this->directory}/bin/systemctl", 0o755);

        foreach (self::UNITS as $unit) {
            symlink("/nonexistent/{$unit}", "{$this->directory}/systemd/{$unit}");
        }
    }

    protected function tearDown(): void
    {
        $this->removeTempDirectory($this->directory);
    }

    public function testLeavesAFailedUnitDown(): void
    {
        $calls = $this->runScript('failed');

        self::assertNotContains('start claude-cert-trainer.service', $calls);
        self::assertStringContainsString('left claude-cert-trainer.service down: it is failed', $this->log());
    }

    public function testStartsAnInactiveUnit(): void
    {
        $calls = $this->runScript('inactive');

        self::assertContains('start claude-cert-trainer.service', $calls);
        self::assertNotContains('start claude-cert-trainer-backup.timer', $calls);
        self::assertStringContainsString('started claude-cert-trainer.service (was inactive', $this->log());
    }

    /**
     * @return list<string>
     */
    private function runScript(string $mainState): array
    {
        $callsFile = "{$this->directory}/calls";
        touch($callsFile);
        $path = getenv('PATH');
        $environment = [
            'PATH' => "{$this->directory}/bin:{$path}",
            'CLAUDE_CERT_TRAINER_APP' => "{$this->directory}/app",
            'CLAUDE_CERT_TRAINER_SYSTEMD_DIR' => "{$this->directory}/systemd",
            'CALLS' => $callsFile,
            'MAIN_STATE' => $mainState,
        ];
        $process = proc_open(['/bin/sh', self::SCRIPT], [], $pipes, env_vars: $environment);
        self::assertIsResource($process);
        self::assertSame(0, proc_close($process));
        $calls = file($callsFile, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($calls);

        return $calls;
    }

    private function log(): string
    {
        return (string)file_get_contents("{$this->directory}/app/log/ensure.log");
    }
}
