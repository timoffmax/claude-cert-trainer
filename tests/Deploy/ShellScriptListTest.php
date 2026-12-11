<?php

declare(strict_types=1);

namespace App\Tests\Deploy;

use PHPUnit\Framework\TestCase;

final class ShellScriptListTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../..';

    private const array SCRIPT_FOLDERS = ['bin', 'deploy', 'tools'];

    private const string SHELL_SHEBANG = '#^\#!\s*(/usr/bin/env\s+|/bin/)(sh|bash)\s#';

    private const int SHEBANG_BYTES = 64;

    private const string LINE_CONTINUATION = "\\\n";

    private const string SHELL_SCRIPTS_LINE = '/^SHELL_SCRIPTS :=(.*)$/m';

    private const string LINE_BREAK = "\n";

    public function testShellcheckTargetListsEveryExecutableShellScript(): void
    {
        self::assertSame($this->executableShellScripts(), $this->listedScripts());
    }

    private function executableShellScripts(): string
    {
        $scripts = [];

        foreach (self::SCRIPT_FOLDERS as $folder) {
            $names = scandir(self::ROOT . "/{$folder}");
            self::assertIsArray($names);

            foreach ($names as $name) {
                if ($this->isShellScript(self::ROOT . "/{$folder}/{$name}")) {
                    $scripts[] = "{$folder}/{$name}";
                }
            }
        }

        sort($scripts);
        $result = implode(self::LINE_BREAK, $scripts);

        return $result;
    }

    private function isShellScript(string $path): bool
    {
        $result = (is_file($path) && is_executable($path));

        if ($result) {
            $start = (string)file_get_contents($path, length: self::SHEBANG_BYTES);
            $result = (1 === preg_match(self::SHELL_SHEBANG, $start));
        }

        return $result;
    }

    private function listedScripts(): string
    {
        $makefile = (string)file_get_contents(self::ROOT . '/Makefile');
        $joined = str_replace(self::LINE_CONTINUATION, ' ', $makefile);
        self::assertSame(1, preg_match(self::SHELL_SCRIPTS_LINE, $joined, $matches));
        $names = preg_split('/\s+/', trim($matches[1]), flags: PREG_SPLIT_NO_EMPTY);
        self::assertIsArray($names);
        sort($names);
        $result = implode(self::LINE_BREAK, $names);

        return $result;
    }
}
