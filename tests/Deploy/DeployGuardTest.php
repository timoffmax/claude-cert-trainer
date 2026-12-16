<?php

declare(strict_types=1);

namespace App\Tests\Deploy;

use App\Tests\TempDirectoryTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the real bin/deploy in a temp repository with a local bare origin. Stubs for ssh, rsync, scp and docker only
 * record their calls; the stub deploy/render-site of the temp repository records the first step after the guard
 * (read_site) and stops the script there, so no build and no remote call happens.
 */
final class DeployGuardTest extends TestCase
{
    use TempDirectoryTrait;

    private const string DEPLOY = __DIR__ . '/../../bin/deploy';

    private const array REMOTE_TOOLS = ['ssh', 'rsync', 'scp', 'docker'];

    private const string RECORDING_STUB = <<<'SH'
        #!/bin/sh
        echo "$(basename "$0") $*" >> "$CALLS"
        exit 0
        SH;

    /** Stands in for deploy/render-site: records that the guard let the script go on, then stops it. */
    private const string RENDER_STUB = <<<'SH'
        #!/bin/sh
        echo "render-site $1" >> "$CALLS"
        exit 3
        SH;

    private const int PAST_THE_GUARD = 3;

    private const int REFUSED = 1;

    private const string REFUSAL = 'ERROR: ';

    private string $directory;

    private string $project;

    protected function setUp(): void
    {
        $this->directory = $this->createTempDirectory('deploy-guard');
        $this->project = "{$this->directory}/project";
        mkdir("{$this->directory}/stubs");
        mkdir("{$this->directory}/home");
        touch("{$this->directory}/calls");

        foreach (self::REMOTE_TOOLS as $tool) {
            $this->writeExecutable("{$this->directory}/stubs/{$tool}", self::RECORDING_STUB);
        }

        $this->git($this->directory, 'init', '--quiet', '--bare', '--initial-branch=main', 'origin.git');
        $this->createRepository($this->project);
    }

    protected function tearDown(): void
    {
        $this->removeTempDirectory($this->directory);
    }

    public function testPassesOnACleanMainThatEqualsOrigin(): void
    {
        $run = $this->runDeploy();

        self::assertSame(self::PAST_THE_GUARD, $run['exit'], $run['output']);
        self::assertStringNotContainsString(self::REFUSAL, $run['output']);
        self::assertStringNotContainsString('WARNING: ', $run['output']);
        self::assertSame(['render-site value'], $this->calls());
    }

    public function testApplyPassesOnACleanMainThatEqualsOrigin(): void
    {
        $run = $this->runDeploy(['--apply']);

        self::assertSame(self::PAST_THE_GUARD, $run['exit'], $run['output']);
        self::assertStringNotContainsString(self::REFUSAL, $run['output']);
        self::assertSame(['render-site value'], $this->calls());
    }

    public function testFetchesOriginBeforeTheCompare(): void
    {
        $clone = "{$this->directory}/clone";
        $this->git($this->directory, 'clone', '--quiet', "{$this->directory}/origin.git", $clone);
        $this->configureIdentity($clone);
        file_put_contents("{$clone}/README", "changed\n");
        $this->git($clone, 'commit', '--quiet', '-am', 'change');
        $this->git($clone, 'push', '--quiet', 'origin', 'main');

        $run = $this->runDeploy(['--apply']);

        self::assertSame(self::REFUSED, $run['exit'], $run['output']);
        self::assertStringContainsString('differs from origin/main', $run['output']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedStates(): iterable
    {
        yield 'a feature branch' => ['feature', 'Deploy runs only from main (current: feature/x)'];
        yield 'a dirty tracked file' => ['dirty', 'uncommitted or untracked files'];
        yield 'an untracked file' => ['untracked', 'uncommitted or untracked files'];
        yield 'a skip-worktree file' => ['skipWorktree', 'assume-unchanged or skip-worktree'];
        yield 'an assume-unchanged file' => ['assumeUnchanged', 'assume-unchanged or skip-worktree'];
        yield 'an unpushed commit' => ['unpushed', 'Local main differs from origin/main'];
        yield 'a local tag that shadows origin/main' => ['shadowingTag', 'Local main differs from origin/main'];
    }

    #[DataProvider('refusedStates')]
    public function testApplyRefuses(string $state, string $message): void
    {
        $this->arrange($state);

        $run = $this->runDeploy(['--apply']);

        self::assertSame(self::REFUSED, $run['exit'], $run['output']);
        self::assertStringContainsString(self::REFUSAL, $run['output']);
        self::assertStringContainsString($message, $run['output']);
        self::assertSame([], $this->calls(), 'nothing may run after a refused guard');
    }

    #[DataProvider('refusedStates')]
    public function testTheDryRunWarnsAndGoesOn(string $state, string $message): void
    {
        $this->arrange($state);

        $run = $this->runDeploy();

        self::assertSame(self::PAST_THE_GUARD, $run['exit'], $run['output']);
        self::assertStringContainsString('WARNING: ', $run['output']);
        self::assertStringContainsString($message, $run['output']);
        self::assertStringNotContainsString(self::REFUSAL, $run['output']);
        self::assertSame(['render-site value'], $this->calls());
    }

    public function testAnExportedGitDirDoesNotRedirectTheCheck(): void
    {
        $other = "{$this->directory}/other";
        $this->createRepository($other);
        $this->feature();

        $run = $this->runDeploy(['--apply'], ['GIT_DIR' => "{$other}/.git", 'GIT_WORK_TREE' => $other]);

        self::assertSame(self::REFUSED, $run['exit'], $run['output']);
        self::assertStringContainsString(self::REFUSAL . 'Deploy runs only from main (current: feature/x)', $run['output']);
        self::assertSame([], $this->calls());
    }

    public function testAFailedFetchStopsTheDryRunToo(): void
    {
        $this->git($this->project, 'remote', 'set-url', 'origin', "{$this->directory}/missing.git");

        $run = $this->runDeploy();

        self::assertSame(self::REFUSED, $run['exit'], $run['output']);
        self::assertStringContainsString(self::REFUSAL . 'git fetch origin main failed', $run['output']);
        self::assertSame([], $this->calls());
    }

    public function testExportsGitNoReplaceObjects(): void
    {
        $deploy = (string)file_get_contents(self::DEPLOY);
        $guard = strpos($deploy, "\ncheck_branch\n");
        $build = strpos($deploy, "\nbuild\n");

        self::assertStringContainsString('git_env_vars="$(git rev-parse --local-env-vars)"', $deploy);
        self::assertStringContainsString("  export GIT_NO_REPLACE_OBJECTS=1\n", $deploy);
        self::assertIsInt($guard);
        self::assertIsInt($build);
        self::assertLessThan($build, $guard);
    }

    private function arrange(string $state): void
    {
        match ($state) {
            'feature' => $this->feature(),
            'dirty' => $this->dirty(),
            'untracked' => $this->untracked(),
            'skipWorktree' => $this->skipWorktree(),
            'assumeUnchanged' => $this->assumeUnchanged(),
            'unpushed' => $this->unpushed(),
            'shadowingTag' => $this->shadowingTag(),
            default => self::fail("unknown state {$state}"),
        };
    }

    private function feature(): void
    {
        $this->git($this->project, 'checkout', '--quiet', '-b', 'feature/x');
    }

    private function dirty(): void
    {
        file_put_contents("{$this->project}/README", "changed\n");
    }

    private function untracked(): void
    {
        file_put_contents("{$this->project}/new-file", "new\n");
    }

    private function skipWorktree(): void
    {
        $this->git($this->project, 'update-index', '--skip-worktree', 'README');
        file_put_contents("{$this->project}/README", "hidden change\n");
    }

    private function assumeUnchanged(): void
    {
        $this->git($this->project, 'update-index', '--assume-unchanged', 'README');
        file_put_contents("{$this->project}/README", "hidden change\n");
    }

    private function unpushed(): void
    {
        file_put_contents("{$this->project}/README", "unpushed\n");
        $this->git($this->project, 'commit', '--quiet', '-am', 'unpushed');
    }

    /** A local commit with a tag named origin/main on it: the guard must still compare with the remote ref. */
    private function shadowingTag(): void
    {
        $this->unpushed();
        $this->git($this->project, 'tag', 'origin/main');
    }

    private function createRepository(string $path): void
    {
        mkdir("{$path}/bin", recursive: true);
        mkdir("{$path}/deploy");
        copy(self::DEPLOY, "{$path}/bin/deploy");
        chmod("{$path}/bin/deploy", 0o755);
        $this->writeExecutable("{$path}/deploy/render-site", self::RENDER_STUB);
        file_put_contents("{$path}/README", "deploy guard test\n");
        file_put_contents("{$path}/.gitignore", "/ignored\n");
        file_put_contents("{$path}/ignored", "an ignored file does not count\n");
        $this->git($path, 'init', '--quiet', '--initial-branch=main');
        $this->configureIdentity($path);
        $this->git($path, 'add', '.');
        $this->git($path, 'commit', '--quiet', '-m', 'initial');
        $this->git($path, 'remote', 'add', 'origin', "{$this->directory}/origin.git");
        $this->git($path, 'push', '--quiet', '--force', 'origin', 'main');
        $this->git($path, 'fetch', '--quiet', 'origin');
    }

    private function configureIdentity(string $path): void
    {
        $this->git($path, 'config', 'user.name', 'Deploy Guard Test');
        $this->git($path, 'config', 'user.email', 'deploy-guard@example.invalid');
    }

    private function writeExecutable(string $path, string $content): void
    {
        file_put_contents($path, $content . "\n");
        chmod($path, 0o755);
    }

    /**
     * @return array<string, string>
     */
    private function environment(): array
    {
        $path = getenv('PATH');

        return [
            'PATH' => "{$this->directory}/stubs:{$path}",
            'HOME' => "{$this->directory}/home",
            'GIT_CONFIG_NOSYSTEM' => '1',
            'CALLS' => "{$this->directory}/calls",
            'DEPLOY_SITE_ENV' => "{$this->directory}/site.env",
        ];
    }

    private function git(string $directory, string ...$arguments): void
    {
        $run = $this->runCommand(['git', '-C', $directory, ...array_values($arguments)], $this->environment());

        self::assertSame(0, $run['exit'], 'git ' . implode(' ', $arguments) . ": {$run['output']}");
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $extraEnvironment
     *
     * @return array{exit: int, output: string}
     */
    private function runDeploy(array $arguments = [], array $extraEnvironment = []): array
    {
        return $this->runCommand(["{$this->project}/bin/deploy", ...$arguments], [...$this->environment(), ...$extraEnvironment]);
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $environment
     *
     * @return array{exit: int, output: string} the output holds stdout, then stderr
     */
    private function runCommand(array $command, array $environment): array
    {
        $descriptors = [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open($command, $descriptors, $pipes, $this->directory, $environment);
        self::assertIsResource($process);
        $output = (string)stream_get_contents($pipes[1]);
        $output .= (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['exit' => proc_close($process), 'output' => $output];
    }

    /**
     * @return list<string>
     */
    private function calls(): array
    {
        $calls = file("{$this->directory}/calls", FILE_IGNORE_NEW_LINES);
        self::assertIsArray($calls);

        return $calls;
    }
}
