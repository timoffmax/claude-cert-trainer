<?php

declare(strict_types=1);

namespace App\Tests\CodeStyle;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/** The code style passes a boolean literal argument only by name (`strict: true`), never by position. */
final class NamedBooleanArgumentTest extends TestCase
{
    private const array SCANNED_DIRECTORIES = [__DIR__ . '/../../src', __DIR__ . '/..'];

    private const array BOOLEAN_LITERALS = ['true', 'false'];

    /** Tokens before "(" that make it a call: a name, a variable, or the end of an expression that returns a callable. */
    private const array CALL_NAME_TOKENS = [T_STRING, T_VARIABLE, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_STATIC, ')', ']'];

    /** Tokens that open a bracket; only "(" after a call name opens a call. */
    private const array OPENING_TOKENS = ['(', '[', T_ATTRIBUTE];

    private const array CLOSING_TOKENS = [')', ']'];

    private const array SKIPPED_TOKENS = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];

    public function testNoCallInSrcOrTestsPassesABooleanLiteralByPosition(): void
    {
        $findings = [];

        foreach (self::SCANNED_DIRECTORIES as $directory) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS));

            foreach ($files as $file) {
                self::assertInstanceOf(SplFileInfo::class, $file);

                if ('php' === $file->getExtension()) {
                    $path = $file->getPathname();
                    $findings = [...$findings, ...$this->findingsOf((string)file_get_contents($path), $path)];
                }
            }
        }

        self::assertSame([], array_values(array_unique($findings)));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function snippets(): iterable
    {
        yield 'positional' => ['<?php foo($a, true);', ['snippet:1']];
        yield 'after an attribute' => ['<?php foo(#[SensitiveParameter] fn($x) => $x, true);', ['snippet:1']];
        yield 'relative name' => ['<?php namespace\foo(false);', ['snippet:1']];
        yield 'named' => ['<?php foo($a, strict: true);', []];
        yield 'array item' => ['<?php foo([true, false, true]);', []];
        yield 'match subject' => ['<?php $b = match (true) { default => 1 };', []];
        yield 'default value' => ['<?php function foo(bool $a = true, bool $b = false) {}', []];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('snippets')]
    public function testScannerFlagsOnlyPositionalBooleanArguments(string $code, array $expected): void
    {
        self::assertSame($expected, $this->findingsOf($code, 'snippet'));
    }

    /**
     * @return list<string>
     */
    private function findingsOf(string $code, string $label): array
    {
        $tokens = array_values(array_filter(token_get_all($code), fn (array|string $token): bool => false === in_array($this->idOf($token), self::SKIPPED_TOKENS, strict: true)));
        $openCalls = [];
        $findings = [];

        foreach ($tokens as $index => $token) {
            $id = $this->idOf($token);
            $previous = (0 < $index) ? $this->idOf($tokens[$index - 1]) : null;
            $next = isset($tokens[$index + 1]) ? $this->idOf($tokens[$index + 1]) : null;

            if (in_array($id, self::OPENING_TOKENS, strict: true)) {
                $openCalls[] = ('(' === $id) && in_array($previous, self::CALL_NAME_TOKENS, strict: true);
            }

            if (in_array($id, self::CLOSING_TOKENS, strict: true)) {
                array_pop($openCalls);
            }

            $isBoolean = (T_STRING === $id) && in_array(strtolower($token[1]), self::BOOLEAN_LITERALS, strict: true);
            $isInCall = (true === end($openCalls));
            $isPositional = in_array($previous, ['(', ','], strict: true) && in_array($next, [',', ')'], strict: true);

            if ($isBoolean && $isInCall && $isPositional) {
                $findings[] = "{$label}:{$token[2]}";
            }
        }

        return $findings;
    }

    /**
     * @param array{int, string, int}|string $token
     */
    private function idOf(array|string $token): int|string
    {
        return is_array($token) ? $token[0] : $token;
    }
}
