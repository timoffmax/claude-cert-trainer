<?php

declare(strict_types=1);

namespace App\Tests\CodeStyle;

use App\Enum\Certification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * No source file outside the enums and the migrations names one certification or lists the domains of all of them,
 * so a page or a run cannot mix two certifications and a new certification needs no change there. The one exception
 * is the default certification of a new account.
 */
final class CertificationScopeTest extends TestCase
{
    private const string SOURCE_DIRECTORY = __DIR__ . '/../../src';

    /** Folders that may name a case: the enums themselves, and the migrations, which are frozen history. */
    private const array FREE_DIRECTORIES = ['Enum', 'Migrations'];

    /** Every domain of every certification at once, or the removed stand-in for "no certification". */
    private const string UNSCOPED_PATTERN = '\bExamTopic::cases\(\)|\bCertification::unscoped\b';

    private const string DEFAULT_FILE = 'Entity/User.php';

    public function testNoSourceFileOutsideTheEnumsNamesACertificationOrListsEveryDomain(): void
    {
        $findings = [];
        $defaults = [];
        $root = realpath(self::SOURCE_DIRECTORY);
        self::assertIsString($root);
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($files as $file) {
            self::assertInstanceOf(SplFileInfo::class, $file);
            $relative = substr($file->getPathname(), strlen($root) + 1);
            $isFree = in_array(strtok($relative, '/'), self::FREE_DIRECTORIES, strict: true);

            if (('php' === $file->getExtension()) && (false === $isFree)) {
                foreach ($this->findingsOf((string)file_get_contents($file->getPathname())) as $line => $isDefault) {
                    $isAccountDefault = $isDefault && (self::DEFAULT_FILE === $relative);

                    if ($isAccountDefault) {
                        $defaults[] = "{$relative}:{$line}";
                    }

                    if (false === $isAccountDefault) {
                        $findings[] = "{$relative}:{$line}";
                    }
                }
            }
        }

        self::assertSame([], $findings);
        self::assertCount(1, $defaults, 'The default certification of a new account is set once, in ' . self::DEFAULT_FILE);
    }

    /**
     * @return iterable<string, array{string, array<int, bool>}>
     */
    public static function snippets(): iterable
    {
        yield 'a named case' => ["<?php\n\$a = Certification::ClaudeArchitect;", [2 => false]];
        yield 'another named case' => ["<?php\nreturn Certification::ClaudeDeveloper->pack();", [2 => false]];
        yield 'every domain' => ["<?php\n\nforeach (ExamTopic::cases() as \$topic) {}", [3 => false]];
        yield 'the removed stand-in' => ["<?php\n\$a = Certification::unscoped();", [2 => false]];
        yield 'the account default' => ["<?php\n    public const Certification DEFAULT_CERTIFICATION = Certification::ClaudeArchitect;", [2 => true]];
        yield 'the selected certification' => ["<?php\n\$a = \$user->getCertification();\n\$b = ExamTopic::of(\$a);\n\$c = Certification::cases();", []];
        yield 'a longer name' => ["<?php\n\$a = Certification::ClaudeArchitectLabel;", []];
        yield 'a lookup by code' => ["<?php\n\$a = Certification::tryFrom(\$code);\n\$b = Certification::FIELD;", []];
    }

    /**
     * @param array<int, bool> $expected
     */
    #[DataProvider('snippets')]
    public function testScannerFlagsNamedCasesAndTheListOfEveryDomain(string $code, array $expected): void
    {
        self::assertSame($expected, $this->findingsOf($code));
    }

    /**
     * @return array<int, bool> by line number: true when the line is the default of a new account
     */
    private function findingsOf(string $code): array
    {
        $result = [];
        $pattern = $this->pattern();
        $defaultPattern = $this->defaultPattern();

        foreach (explode("\n", $code) as $index => $line) {
            if (1 === preg_match($pattern, $line)) {
                $result[$index + 1] = (1 === preg_match($defaultPattern, $line));
            }
        }

        return $result;
    }

    /**
     * Returns the pattern of a line that names a case of Certification, built from the names of its cases, or that
     * matches UNSCOPED_PATTERN.
     */
    private function pattern(): string
    {
        $names = $this->caseNames();
        $unscoped = self::UNSCOPED_PATTERN;

        return "/\\bCertification::(?:{$names})\\b|{$unscoped}/";
    }

    /**
     * Returns the pattern of the line that sets the certification of a new account.
     */
    private function defaultPattern(): string
    {
        $names = $this->caseNames();

        return "/^\\s*public const Certification DEFAULT_CERTIFICATION = Certification::(?:{$names});$/";
    }

    /**
     * Returns the names of the cases of Certification as a pattern alternation.
     */
    private function caseNames(): string
    {
        return implode('|', array_column(Certification::cases(), 'name'));
    }
}
