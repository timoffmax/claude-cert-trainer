<?php

declare(strict_types=1);

namespace App\Tests\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/** Checks every template against the CSP: no style attribute, no style element, no on* handler, no inline script. */
final class TemplateCspTest extends TestCase
{
    private const string TEMPLATES = __DIR__ . '/../../templates';

    private const string TEMPLATE_SUFFIX = '.html.twig';

    private const array FORBIDDEN = [
        'style attribute' => '/\sstyle\s*=/i',
        'style element' => '/<style[\s>]/i',
        'event handler attribute' => '/\son[a-z]+\s*=/i',
        'inline script' => '/<script(?![^>]*\ssrc\s*=)[^>]*>/i',
        'importmap function (prints an inline script)' => '/\bimportmap\s*\(/',
    ];

    #[DataProvider('templates')]
    public function testTemplateHasNothingTheCspRefuses(string $path): void
    {
        $source = (string)file_get_contents($path);
        $found = [];

        foreach (self::FORBIDDEN as $name => $pattern) {
            if (1 === preg_match($pattern, $source)) {
                $found[] = $name;
            }
        }

        self::assertSame([], $found, $path);
    }

    public function testTheTemplateFolderHasTemplates(): void
    {
        $templates = iterator_to_array(self::templates());

        self::assertNotSame([], $templates);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function templates(): iterable
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::TEMPLATES, RecursiveDirectoryIterator::SKIP_DOTS));

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            $path = $file->getPathname();

            if (str_ends_with($path, self::TEMPLATE_SUFFIX)) {
                yield $path => [$path];
            }
        }
    }
}
