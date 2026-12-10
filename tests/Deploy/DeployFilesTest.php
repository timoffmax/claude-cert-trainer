<?php

declare(strict_types=1);

namespace App\Tests\Deploy;

use App\EventListener\SecurityHeadersListener;
use App\Tests\TempDirectoryTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DeployFilesTest extends TestCase
{
    use TempDirectoryTrait;

    private const string PROJECT = __DIR__ . '/../..';

    private const string DEPLOY = self::PROJECT . '/deploy';

    private const string TEMPLATES = self::DEPLOY . '/templates';

    private const string RENDER = self::DEPLOY . '/render-site';

    private const string TRUSTED_HOSTS_CHECK = self::DEPLOY . '/check-trusted-hosts.php';

    private const string SITE_FIXTURE = __DIR__ . '/../Fixtures/deploy/site.env';

    private const string APP_ROOT = '/srv/a@b/claude-cert-trainer';

    private const array UNITS = ['claude-cert-trainer.service', 'claude-cert-trainer-backup.service'];

    private const array RENDERED_FILES = [
        'Caddyfile',
        'claude-cert-trainer.service',
        'claude-cert-trainer-backup.service',
        'claude-cert-trainer-backup.timer',
        'claude-cert-trainer.cron',
    ];

    /** The plan's sandbox, in both service units, with the values of the site fixture. */
    private const array HARDENING = [
        'User=claudecerttrainer',
        'Group=claudecerttrainer',
        'UMask=0077',
        'PrivateTmp=yes',
        'ProtectSystem=strict',
        'ProtectHome=yes',
        'TemporaryFileSystem=/run:ro',
        'ReadWritePaths=' . self::APP_ROOT . '/data',
        'InaccessiblePaths=' . self::APP_ROOT . '/credentials -/srv/other-app /srv/secret',
        'NoNewPrivileges=yes',
        'CapabilityBoundingSet=',
        'PrivateDevices=yes',
        'ProtectKernelModules=yes',
        'ProtectKernelLogs=yes',
        'ProtectClock=yes',
        'ProtectHostname=yes',
        'RestrictAddressFamilies=AF_INET AF_UNIX',
        'RestrictNamespaces=yes',
        'RestrictRealtime=yes',
        'RestrictSUIDSGID=yes',
        'LockPersonality=yes',
        'MemoryDenyWriteExecute=yes',
        'SystemCallArchitectures=native',
        'SystemCallFilter=@system-service',
        'SystemCallFilter=~@privileged @resources connect',
        'SystemCallErrorNumber=EPERM',
        'IPAddressDeny=any',
        'LimitNOFILE=4096',
    ];

    /** Each of them undoes TemporaryFileSystem=/run:ro on systemd 249, or is ignored there. */
    private const array FORBIDDEN = ['ProtectProc', 'ProtectKernelTunables', 'ProtectControlGroups', 'LoadCredentialEncrypted'];

    private const string FRANKENPHP = self::PROJECT . '/tools/frankenphp';

    private const string PROJECT_PHP = self::PROJECT . '/tools/php';

    private const string FIXTURE_TRUSTED_HOSTS = "TRUSTED_HOSTS='^(192\\.0\\.2\\.10|trainer\\.test)$'";

    private const string FIXTURE_TLS_NAMES = 'TLS_NAMES=trainer.test';

    private const string PINNED_LINUX_X86_64 = '8b542302d404a4d5209bff4e66fd18001c03973f03c28f06dd1f4f0cb5b7233f';

    private const string PINNED_TAILWIND_LINUX_X64 = 'e47695cee3f0d90623a91f3939b08bdee610eb5ad99340adff9d4145b284d6cc';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = $this->createTempDirectory('deploy');
        $render = $this->runRender(['render', self::SITE_FIXTURE, $this->directory]);
        self::assertSame(0, $render['exit'], $render['stderr']);
    }

    protected function tearDown(): void
    {
        $this->removeTempDirectory($this->directory);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function units(): iterable
    {
        foreach (self::UNITS as $unit) {
            yield $unit => [$unit];
        }
    }

    #[DataProvider('units')]
    public function testUnitHasThePlanSandbox(string $unit): void
    {
        $lines = $this->directives($this->rendered($unit));

        foreach (self::HARDENING as $directive) {
            self::assertContains($directive, $lines, "{$unit} lacks {$directive}");
        }
    }

    #[DataProvider('units')]
    public function testUnitAvoidsTheSystemd249Traps(string $unit): void
    {
        $lines = $this->directives(self::TEMPLATES . "/{$unit}");

        foreach ($lines as $line) {
            foreach (self::FORBIDDEN as $key) {
                self::assertStringStartsNotWith("{$key}=", $line, "{$unit} sets {$key}");
            }

            self::assertStringNotContainsString('%d', $line, "{$unit} uses the %d specifier");
        }
    }

    public function testBothUnitsShareTheEnvironmentAndCredentials(): void
    {
        $main = $this->directives($this->rendered('claude-cert-trainer.service'));
        $backup = $this->directives($this->rendered('claude-cert-trainer-backup.service'));

        self::assertSame($this->matching($main, 'Environment='), $this->matching($backup, 'Environment='));
        self::assertSame($this->matching($main, 'LoadCredential='), $this->matching($backup, 'LoadCredential='));
        self::assertCount(1, $this->matching($main, 'LoadCredential='));
        self::assertContains('Environment=DATABASE_URL=sqlite:///' . self::APP_ROOT . '/data/db/cert.sqlite', $main);
    }

    public function testMainUnitRunsTheStartCommandsInOrder(): void
    {
        $lines = $this->directives($this->rendered('claude-cert-trainer.service'));
        $starts = $this->matching($lines, 'ExecStartPre=');
        $root = self::APP_ROOT;
        $console = "{$root}/bin/frankenphp php-cli {$root}/app/bin/console";

        self::assertSame(
            [
                "ExecStartPre=/bin/rm -rf {$root}/data/var/cache/prod",
                "ExecStartPre={$console} cache:warmup",
                "ExecStartPre={$console} app:db:backup --pre-start",
                "ExecStartPre={$console} doctrine:migrations:migrate --no-interaction --allow-no-migration",
                "ExecStartPre=-{$console} app:bank:import --if-changed",
            ],
            $starts,
        );
        self::assertContains('IPAddressAllow=192.0.2.0/24 198.51.100.0/24', $lines);
        self::assertContains('Type=exec', $lines);
        self::assertContains('Description=claude-cert-trainer: Claude Architect exam trainer (test server, port 8793)', $lines);
    }

    public function testCredentialNamesMatchTheProdEnvFile(): void
    {
        $credentials = $this->matching($this->directives($this->rendered('claude-cert-trainer.service')), 'LoadCredential=');
        $names = array_map(static fn (string $line): string => explode(':', substr($line, strlen('LoadCredential=')))[0], $credentials);
        $envProd = (string)file_get_contents(self::PROJECT . '/.env.prod');

        foreach ($names as $name) {
            self::assertStringContainsString("\${CREDENTIALS_DIRECTORY}/{$name}\n", $envProd);
        }
    }

    public function testCaddyfileServesTheLanAddressOnly(): void
    {
        $caddyfile = (string)file_get_contents($this->rendered('Caddyfile'));

        self::assertStringContainsString("\nhttps://192.0.2.10:8793, https://trainer.test:8793 {\n", $caddyfile);
        self::assertStringContainsString("\tbind 192.0.2.10\n", $caddyfile);
        self::assertStringContainsString("\t@outside not remote_ip 192.0.2.0/24 198.51.100.0/24\n\trespond @outside 403\n", $caddyfile);
        self::assertStringContainsString("\tadmin off\n", $caddyfile);
        self::assertStringContainsString('root * ' . self::APP_ROOT . '/app/public', $caddyfile);
    }

    public function testCaddyfileServesHttpsFromTheLocalCaOnTheAppPortOnly(): void
    {
        $caddyfile = (string)file_get_contents($this->rendered('Caddyfile'));

        self::assertStringContainsString("\tbind 192.0.2.10\n\ttls internal\n", $caddyfile);
        self::assertStringContainsString("\tauto_https disable_redirects\n\tskip_install_trust\n\tocsp_stapling off\n", $caddyfile);
        self::assertStringContainsString("\t\tlistener_wrappers {\n\t\t\thttp_redirect\n\t\t\ttls\n\t\t}\n", $caddyfile);
        self::assertStringNotContainsString('http://', $caddyfile);
        self::assertStringNotContainsString('auto_https off', $caddyfile);
        self::assertDoesNotMatchRegularExpression('/:(80|443)\b/', $caddyfile);
    }

    public function testCaddyfileWithoutTlsNamesServesTheAddressOnly(): void
    {
        $fixture = (string)file_get_contents(self::SITE_FIXTURE);
        $siteFile = "{$this->directory}/address-site.env";
        file_put_contents($siteFile, str_replace("TLS_NAMES=trainer.test\n", '', $fixture));
        $output = "{$this->directory}/address-build";
        $render = $this->runRender(['render', $siteFile, $output]);

        self::assertSame(0, $render['exit'], $render['stderr']);
        self::assertStringContainsString("\nhttps://192.0.2.10:8793 {\n", (string)file_get_contents("{$output}/deploy/Caddyfile"));
    }

    public function testRenderedCaddyfileAdapts(): void
    {
        $config = $this->adaptedCaddyfile();
        $server = $this->at($config, 'apps', 'http', 'servers', 'srv0');
        $policy = $this->at($config, 'apps', 'tls', 'automation', 'policies', 0);

        self::assertSame(['192.0.2.10:8793'], $this->at($server, 'listen'));
        self::assertSame([['wrapper' => 'http_redirect'], ['wrapper' => 'tls']], $this->at($server, 'listener_wrappers'));
        self::assertSame(['disable_redirects' => true], $this->at($server, 'automatic_https'));
        self::assertSame([['module' => 'internal']], $this->at($policy, 'issuers'));
        self::assertSame(['192.0.2.10', 'trainer.test'], $this->at($policy, 'subjects'));
        self::assertFalse($this->at($config, 'apps', 'pki', 'certificate_authorities', 'local', 'install_trust'));
    }

    public function testCaddyfileAnswersAnyOtherHostWith421(): void
    {
        $caddyfile = (string)file_get_contents($this->rendered('Caddyfile'));
        $routes = $this->at($this->adaptedCaddyfile(), 'apps', 'http', 'servers', 'srv0', 'routes');
        self::assertIsArray($routes);
        $catchAll = $this->at($routes, count($routes) - 1);
        self::assertIsArray($catchAll);
        $handlers = $this->at($catchAll, 'handle', 0, 'routes', 0, 'handle');

        self::assertStringEndsWith("\nhttps://:8793 {\n\tbind 192.0.2.10\n\theader -Server\n\trespond 421\n}\n", $caddyfile);
        self::assertArrayNotHasKey('match', $catchAll);
        self::assertSame(['Server'], $this->at($handlers, 0, 'response', 'delete'));
        self::assertSame(['handler' => 'static_response', 'status_code' => 421], $this->at($handlers, 1));
    }

    public function testCaddyfileSetsTheSecurityHeadersOfTheAppOnlyWhenMissing(): void
    {
        $caddyfile = (string)file_get_contents($this->rendered('Caddyfile'));

        foreach (SecurityHeadersListener::HEADERS as $name => $value) {
            $line = (str_contains($value, ' ')) ? "\t\t?{$name} \"{$value}\"\n" : "\t\t?{$name} {$value}\n";
            self::assertStringContainsString($line, $caddyfile);
        }
    }

    public function testRenderWritesTheProdTrustedHosts(): void
    {
        $envProdLocal = (string)file_get_contents("{$this->directory}/.env.prod.local");

        self::assertStringContainsString("\nTRUSTED_HOSTS='^(192\\.0\\.2\\.10|trainer\\.test)$'\n", $envProdLocal);
        self::assertStringNotContainsString("\nTRUSTED_HOSTS=", (string)file_get_contents(self::PROJECT . '/.env.prod'));
    }

    public function testRenderWritesTheFirstTlsNameAsDefaultUri(): void
    {
        $envProdLocal = (string)file_get_contents("{$this->directory}/.env.prod.local");

        self::assertStringEndsWith("\nDEFAULT_URI=https://trainer.test:8793\n", $envProdLocal);
    }

    public function testRenderWithoutTlsNamesWritesTheAddressAsDefaultUri(): void
    {
        $fixture = (string)file_get_contents(self::SITE_FIXTURE);
        $siteFile = "{$this->directory}/address-site.env";
        file_put_contents($siteFile, str_replace("TLS_NAMES=trainer.test\n", "TLS_NAMES=\n", $fixture));
        $output = "{$this->directory}/address-build";
        $render = $this->runRender(['render', $siteFile, $output]);

        self::assertSame(0, $render['exit'], $render['stderr']);
        self::assertStringEndsWith("\nDEFAULT_URI=https://192.0.2.10:8793\n", (string)file_get_contents("{$output}/.env.prod.local"));
    }

    public function testRenderRefusesATlsNameThatTheTrustedHostsRefuse(): void
    {
        $fixture = (string)file_get_contents(self::SITE_FIXTURE);
        $siteFile = "{$this->directory}/untrusted-site.env";
        file_put_contents($siteFile, str_replace('TLS_NAMES=trainer.test', 'TLS_NAMES=other.test', $fixture));
        $render = $this->runRender(['render', $siteFile, "{$this->directory}/untrusted-build"]);

        self::assertSame(1, $render['exit']);
        self::assertStringContainsString('does not match other.test, so the app would answer it 400', $render['stderr']);
    }

    public function testRenderChecksTheTlsNamesCaseInsensitive(): void
    {
        $render = $this->renderWith(self::FIXTURE_TLS_NAMES, 'TLS_NAMES=Trainer.TEST');

        self::assertSame(0, $render['exit'], $render['stderr']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function trustedHostsLists(): iterable
    {
        yield 'comma list' => ["TRUSTED_HOSTS='^192\\.0\\.2\\.10$,^trainer\\.test$'"];
        yield 'pcre escapes with a comma in a quantifier' => ["TRUSTED_HOSTS='^(\\d{1,3}(\\.\\d{1,3}){3}|trainer\\.test)$'"];
        yield 'pcre-only group' => ["TRUSTED_HOSTS='^(?:192\\.0\\.2\\.10|trainer\\.test)$'"];
    }

    #[DataProvider('trustedHostsLists')]
    public function testRenderReadsTheTrustedHostsLikeSymfony(string $trustedHosts): void
    {
        $render = $this->renderWith(self::FIXTURE_TRUSTED_HOSTS, $trustedHosts);

        self::assertSame(0, $render['exit'], $render['stderr']);
    }

    public function testRenderRefusesAnInvalidTrustedHostsPattern(): void
    {
        $render = $this->renderWith(self::FIXTURE_TRUSTED_HOSTS, "TRUSTED_HOSTS='^(192\\.0\\.2\\.10|trainer\\.test$'");

        self::assertSame(1, $render['exit']);
        self::assertStringContainsString('is no valid PCRE (preg_match(): Compilation failed: missing closing parenthesis', $render['stderr']);
    }

    public function testRenderRefusesAFalsyTrustedHosts(): void
    {
        $render = $this->renderWith(self::FIXTURE_TRUSTED_HOSTS, 'TRUSTED_HOSTS=0');

        self::assertSame(1, $render['exit']);
        self::assertStringContainsString("TRUSTED_HOSTS='0' is falsy, so the app would answer every host", $render['stderr']);
    }

    public function testTrustedHostsCheckRefusesAnEmptyTrustedHosts(): void
    {
        $check = $this->runCommand([$this->renderPhp(), self::TRUSTED_HOSTS_CHECK, '', '192.0.2.10']);

        self::assertSame(2, $check['exit']);
        self::assertStringContainsString("TRUSTED_HOSTS='' is falsy, so the app would answer every host", $check['stderr']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function patternsTrustingAnyHost(): iterable
    {
        yield 'empty alternative' => ['^192\\.0\\.2\\.10$|'];
        yield 'any character' => ['.'];
        yield 'unanchored optional group' => ['(trainer\\.test)?'];
    }

    #[DataProvider('patternsTrustingAnyHost')]
    public function testTrustedHostsCheckRefusesAPatternThatTrustsAnyHost(string $pattern): void
    {
        $check = $this->runCommand([$this->renderPhp(), self::TRUSTED_HOSTS_CHECK, $pattern, '192.0.2.10']);

        self::assertSame(2, $check['exit']);
        self::assertStringContainsString('matches untrusted.invalid, a reserved name no client uses, so it trusts names nobody listed', $check['stderr']);
    }

    public function testTrustedHostsCheckRefusesAPatternWhoseCanaryCheckFails(): void
    {
        $check = $this->runCommand([$this->renderPhp(), self::TRUSTED_HOSTS_CHECK, '^$|(?:(?:[a-z.]*)*)*!', '192.0.2.10']);

        self::assertSame(2, $check['exit']);
        self::assertStringContainsString('could not be checked against untrusted.invalid', $check['stderr']);
    }

    public function testTrustedHostsCheckTellsAnInvalidPatternFromOneThatFailsToRun(): void
    {
        $invalid = $this->runCommand([$this->renderPhp(), self::TRUSTED_HOSTS_CHECK, '(', '192.0.2.10']);
        $failing = $this->runCommand([$this->renderPhp(), self::TRUSTED_HOSTS_CHECK, '(?R)', '192.0.2.10']);
        $failingWithoutJit = $this->runCommand([$this->renderPhp(), '-d', 'pcre.jit=0', self::TRUSTED_HOSTS_CHECK, '(?R)', '192.0.2.10']);

        $unknownModifier = $this->runCommand([$this->renderPhp(), self::TRUSTED_HOSTS_CHECK, 'a}', '192.0.2.10']);
        $noEndingDelimiter = $this->runCommand([$this->renderPhp(), self::TRUSTED_HOSTS_CHECK, 'a{', '192.0.2.10']);

        foreach ([$invalid, $unknownModifier, $noEndingDelimiter] as $run) {
            self::assertSame(2, $run['exit']);
            self::assertStringContainsString('is no valid PCRE', $run['stderr']);
        }

        foreach ([$failing, $failingWithoutJit] as $run) {
            self::assertSame(2, $run['exit']);
            self::assertStringContainsString("the pattern '(?R)' could not be checked (", $run['stderr']);
            self::assertStringNotContainsString('is no valid PCRE', $run['stderr']);
        }
    }

    public function testTrustedHostsCheckAcceptsAnAnchoredPatternWithAnOptionalGroup(): void
    {
        $check = $this->runCommand([$this->renderPhp(), self::TRUSTED_HOSTS_CHECK, '^(trainer\\.test)?$', 'trainer.test']);

        self::assertSame(0, $check['exit']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function emptyTrustedHostsPatterns(): iterable
    {
        yield 'two commas' => ["TRUSTED_HOSTS='^192\\.0\\.2\\.10$,,^trainer\\.test$'"];
        yield 'trailing comma' => ["TRUSTED_HOSTS='^(192\\.0\\.2\\.10|trainer\\.test)$,'"];
    }

    #[DataProvider('emptyTrustedHostsPatterns')]
    public function testRenderRefusesAnEmptyTrustedHostsPattern(string $trustedHosts): void
    {
        $render = $this->renderWith(self::FIXTURE_TRUSTED_HOSTS, $trustedHosts);

        self::assertSame(1, $render['exit']);
        self::assertStringContainsString('holds an empty pattern', $render['stderr']);
    }

    public function testRenderRefusesABindAddressThatTheTrustedHostsRefuse(): void
    {
        $render = $this->renderWith(self::FIXTURE_TRUSTED_HOSTS, "TRUSTED_HOSTS='^trainer\\.test$'");

        self::assertSame(1, $render['exit']);
        self::assertStringContainsString('does not match 192.0.2.10, so the app would answer it 400', $render['stderr']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function numericLastLabels(): iterable
    {
        yield 'decimal' => ['trainer.8793'];
        yield 'hex' => ['trainer.0x1F'];
        yield 'bare hex prefix' => ['trainer.0x'];
    }

    #[DataProvider('numericLastLabels')]
    public function testRenderRefusesATlsNameWithANumericLastLabel(string $name): void
    {
        $render = $this->renderWith(self::FIXTURE_TLS_NAMES, "TLS_NAMES={$name}");

        self::assertSame(1, $render['exit']);
        self::assertStringContainsString("TLS_NAMES: {$name} ends in a numeric label", $render['stderr']);
    }

    public function testRenderRefusesARepeatedTlsName(): void
    {
        $render = $this->renderWith(self::FIXTURE_TLS_NAMES, 'TLS_NAMES=trainer.test Trainer.Test');

        self::assertSame(1, $render['exit']);
        self::assertStringContainsString('TLS_NAMES: Trainer.Test is there twice', $render['stderr']);
    }

    public function testRenderStopsWhenItsPhpFails(): void
    {
        $render = $this->runCommand(['/usr/bin/env', 'bash', self::RENDER, 'render', self::SITE_FIXTURE, "{$this->directory}/no-php"], ['PHP' => '/nonexistent/php']);

        self::assertSame(1, $render['exit']);
        self::assertStringContainsString('/nonexistent/php', $render['stderr']);
        self::assertFileDoesNotExist("{$this->directory}/no-php/deploy/claude-cert-trainer.service");
    }

    public function testRenderWritesTheSiteTimezone(): void
    {
        $envProdLocal = (string)file_get_contents("{$this->directory}/.env.prod.local");

        self::assertStringContainsString("\nAPP_TIMEZONE=Europe/Berlin\n", $envProdLocal);
    }

    public function testEmptyTimezoneKeepsTheDefault(): void
    {
        $fixture = (string)file_get_contents(self::SITE_FIXTURE);
        $siteFile = "{$this->directory}/utc-site.env";
        file_put_contents($siteFile, str_replace('APP_TIMEZONE=Europe/Berlin', 'APP_TIMEZONE=', $fixture));
        $output = "{$this->directory}/utc-build";
        $render = $this->runRender(['render', $siteFile, $output]);

        self::assertSame(0, $render['exit'], $render['stderr']);
        self::assertStringNotContainsString('APP_TIMEZONE', (string)file_get_contents("{$output}/.env.prod.local"));
    }

    public function testCronKeepsTheUserForTheServer(): void
    {
        $cron = $this->directives($this->rendered('claude-cert-trainer.cron'));
        $script = self::APP_ROOT . '/app/deploy/ensure-running';

        self::assertCount(2, $cron);
        self::assertStringStartsWith('@reboot @CRON_USER@ for i in ', $cron[0]);
        self::assertSame("*/15 * * * * @CRON_USER@ [ -x {$script} ] && {$script}", $cron[1]);
    }

    public function testRenderedFilesKeepNoOtherPlaceholder(): void
    {
        foreach (self::RENDERED_FILES as $name) {
            $text = (string)file_get_contents($this->rendered($name));
            $rest = str_replace('@CRON_USER@', '', $text);

            self::assertDoesNotMatchRegularExpression('/@[A-Z_]+@/', $rest, $name);
        }
    }

    public function testTemplatesHoldNoSiteValue(): void
    {
        foreach (self::RENDERED_FILES as $name) {
            $text = (string)file_get_contents(self::TEMPLATES . "/{$name}");

            self::assertDoesNotMatchRegularExpression('/\b\d{1,3}(\.\d{1,3}){3}\b/', $text, "{$name} holds an IPv4 address");
            self::assertStringContainsString('@APP_ROOT@', $text, $name);
        }
    }

    public function testExampleSiteFileRenders(): void
    {
        $output = $this->createTempDirectory('deploy-example');
        $render = $this->runRender(['render', self::DEPLOY . '/site.env.example', $output]);
        $isRendered = is_file("{$output}/deploy/claude-cert-trainer.service");
        $this->removeTempDirectory($output);

        self::assertSame(0, $render['exit'], $render['stderr']);
        self::assertTrue($isRendered);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function badSiteLines(): iterable
    {
        yield 'port too high' => ['PORT=8793', 'PORT=70000'];
        yield 'space in app root' => ['APP_ROOT=/srv/a@b/claude-cert-trainer', 'APP_ROOT=/srv/cert trainer'];
        yield 'dots in app root' => ['APP_ROOT=/srv/a@b/claude-cert-trainer', 'APP_ROOT=/srv/../etc'];
        yield 'relative app root' => ['APP_ROOT=/srv/a@b/claude-cert-trainer', 'APP_ROOT=srv/claude-cert-trainer'];
        yield 'host name as bind address' => ['BIND_ADDRESS=192.0.2.10', 'BIND_ADDRESS=trainer.test'];
        yield 'no prefix length' => ['LAN_CIDR=192.0.2.0/24 198.51.100.0/24', 'LAN_CIDR=192.0.2.0'];
        yield 'quote in trusted hosts' => ["TRUSTED_HOSTS='^(192\\.0\\.2\\.10|trainer\\.test)$'", "TRUSTED_HOSTS=a'b"];
        yield 'relative extra path' => ['EXTRA_INACCESSIBLE_PATHS=-/srv/other-app /srv/secret', 'EXTRA_INACCESSIBLE_PATHS=other'];
        yield 'quote in time zone' => ['APP_TIMEZONE=Europe/Berlin', "APP_TIMEZONE=Europe/Ber'lin"];
        yield 'wildcard tls name' => ['TLS_NAMES=trainer.test', 'TLS_NAMES=*.trainer.test'];
        yield 'url as tls name' => ['TLS_NAMES=trainer.test', 'TLS_NAMES=https://trainer.test'];
        yield 'bind address as tls name' => ['TLS_NAMES=trainer.test', 'TLS_NAMES=192.0.2.10'];
        yield 'ipv4 literal as tls name' => ['TLS_NAMES=trainer.test', 'TLS_NAMES=trainer.test 198.51.100.7'];
        yield 'numeric tls name' => ['TLS_NAMES=trainer.test', 'TLS_NAMES=8793'];
        yield 'tls label above 63' => ['TLS_NAMES=trainer.test', 'TLS_NAMES=' . str_repeat('a', 64) . '.test'];
        yield 'tls name above 253' => ['TLS_NAMES=trainer.test', 'TLS_NAMES=' . str_repeat(str_repeat('a', 63) . '.', 4) . 'test'];
        yield 'tls name not trusted' => ['TLS_NAMES=trainer.test', 'TLS_NAMES=trainer.test other.test'];
        yield 'bind address not trusted' => [self::FIXTURE_TRUSTED_HOSTS, "TRUSTED_HOSTS='^(?:trainer\\.test)$'"];
        yield 'unknown arch' => ['SERVER_ARCH=aarch64', 'SERVER_ARCH=i386'];
        yield 'unknown key' => ['SERVER_ARCH=aarch64', "SERVER_ARCH=aarch64\nEXTRA_KEY=1"];
        yield 'repeated key' => ['PORT=8793', "PORT=8793\nPORT=8794"];
        yield 'missing key' => ["PORT=8793\n", ''];
    }

    #[DataProvider('badSiteLines')]
    public function testRenderRefusesABadSiteFile(string $line, string $replacement): void
    {
        $fixture = (string)file_get_contents(self::SITE_FIXTURE);
        $site = str_replace($line, $replacement, $fixture);
        $siteFile = "{$this->directory}/bad-site.env";
        file_put_contents($siteFile, $site);
        $output = "{$this->directory}/bad-build";
        $render = $this->runRender(['render', $siteFile, $output]);

        self::assertNotSame($fixture, $site);
        self::assertNotSame(0, $render['exit']);
        self::assertFileDoesNotExist("{$output}/deploy/claude-cert-trainer.service");
    }

    public function testValuePrintsOneCheckedValue(): void
    {
        $value = $this->runRender(['value', self::SITE_FIXTURE, 'DEPLOY_HOST']);

        self::assertSame(0, $value['exit'], $value['stderr']);
        self::assertSame("test-server\n", $value['stdout']);
    }

    public function testPhpIniTurnsBothJitsOff(): void
    {
        $settings = parse_ini_file(self::DEPLOY . '/php.d/app.ini', scanner_mode: INI_SCANNER_RAW);
        self::assertIsArray($settings);

        self::assertSame('disable', $settings['opcache.jit']);
        self::assertSame('0', $settings['opcache.jit_buffer_size']);
        self::assertSame('0', $settings['pcre.jit']);
        self::assertSame('0', $settings['opcache.validate_timestamps']);
        self::assertSame('0', $settings['expose_php']);
        self::assertSame('0', $settings['allow_url_fopen']);
        self::assertSame('UTC', $settings['date.timezone']);
    }

    public function testBinaryChecksumsArePinned(): void
    {
        $lines = file(self::DEPLOY . '/frankenphp.sha256sums', FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines);
        $assets = [];

        foreach ($lines as $line) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}  frankenphp-[a-z0-9_-]+$/', $line);
            [$sum, $asset] = explode('  ', $line);
            $assets[$asset] = $sum;
        }

        self::assertSame(['frankenphp-linux-aarch64', 'frankenphp-linux-x86_64', 'frankenphp-mac-arm64'], array_keys($assets));
        self::assertSame(self::PINNED_LINUX_X86_64, $assets['frankenphp-linux-x86_64']);
    }

    public function testTailwindChecksumsArePinned(): void
    {
        $lines = file(self::DEPLOY . '/tailwind.sha256sums', FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines);
        $assets = [];

        foreach ($lines as $line) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}  tailwindcss-[a-z0-9-]+$/', $line);
            [$sum, $asset] = explode('  ', $line);
            $assets[$asset] = $sum;
        }

        self::assertSame(['tailwindcss-linux-arm64', 'tailwindcss-linux-x64', 'tailwindcss-macos-arm64'], array_keys($assets));
        self::assertSame(self::PINNED_TAILWIND_LINUX_X64, $assets['tailwindcss-linux-x64']);
    }

    public function testTheTailwindBundleRunsThePinnedBinaryAndNeverDownloadsOne(): void
    {
        $config = (string)file_get_contents(self::PROJECT . '/config/packages/symfonycasts_tailwind.yaml');
        $gitignore = (string)file_get_contents(self::PROJECT . '/.gitignore');

        self::assertStringContainsString("binary: '%kernel.project_dir%/tools/tailwindcss'", $config);
        self::assertStringNotContainsString('binary_version', $config);
        self::assertMatchesRegularExpression('#^/tools/tailwindcss$#m', $gitignore);
    }

    public function testComposerChecksumIsPinned(): void
    {
        $sum = (string)file_get_contents(self::PROJECT . '/tools/composer.sha256sums');

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}  composer-\d+\.\d+\.\d+\.phar\n$/', $sum);
    }

    private function rendered(string $name): string
    {
        return "{$this->directory}/deploy/{$name}";
    }

    /**
     * Render the site fixture with one line replaced.
     *
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function renderWith(string $line, string $replacement): array
    {
        $fixture = (string)file_get_contents(self::SITE_FIXTURE);
        $site = str_replace($line, $replacement, $fixture);
        self::assertNotSame($fixture, $site);
        $siteFile = "{$this->directory}/changed-site.env";
        file_put_contents($siteFile, $site);

        return $this->runRender(['render', $siteFile, "{$this->directory}/changed-build"]);
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runRender(array $arguments): array
    {
        return $this->runCommand(['/usr/bin/env', 'bash', self::RENDER, ...$arguments], ['PHP' => $this->renderPhp()]);
    }

    /** The PHP of this test run for render-site: PHP_BINARY, or tools/php under FrankenPHP (its php-cli mode). */
    private function renderPhp(): string
    {
        $result = PHP_BINARY;

        if (basename(self::FRANKENPHP) === basename(PHP_BINARY)) {
            $result = self::PROJECT_PHP;
        }

        return $result;
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $environment variables set on top of this process's environment
     *
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runCommand(array $command, array $environment = []): array
    {
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open($command, $descriptors, $pipes, null, [...getenv(), ...$environment]);
        self::assertIsResource($process);
        $stdout = (string)stream_get_contents($pipes[1]);
        $stderr = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /**
     * The rendered Caddyfile as Caddy's JSON config (tools/frankenphp adapt); skips the test without the binary.
     *
     * @return array<mixed>
     */
    private function adaptedCaddyfile(): array
    {
        if (false === is_executable(self::FRANKENPHP)) {
            self::markTestSkipped('tools/frankenphp is missing (tools/fetch-frankenphp downloads it)');
        }

        $command = [self::FRANKENPHP, 'adapt', '--config', $this->rendered('Caddyfile'), '--adapter', 'caddyfile'];
        $adapt = $this->runCommand($command);
        self::assertSame(0, $adapt['exit'], $adapt['stderr']);
        $result = json_decode($adapt['stdout'], associative: true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($result);

        return $result;
    }

    /** One value of a decoded JSON document, found by its keys. */
    private function at(mixed $data, string|int ...$keys): mixed
    {
        $result = $data;

        foreach ($keys as $key) {
            self::assertIsArray($result);
            self::assertArrayHasKey($key, $result);
            $result = $result[$key];
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    private function directives(string $file): array
    {
        $lines = file($file, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines);

        return array_values(array_filter($lines, static fn (string $line): bool => ('' !== $line) && ('#' !== $line[0])));
    }

    /**
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private function matching(array $lines, string $prefix): array
    {
        return array_values(array_filter($lines, static fn (string $line): bool => str_starts_with($line, $prefix)));
    }
}
