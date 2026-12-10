<?php

declare(strict_types=1);

namespace App\Tests\Css;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Checks assets/styles/app.css: every colour is a token, both dark blocks match, and the pairs keep WCAG AA contrast. */
final class ThemeStylesheetTest extends TestCase
{
    private const string STYLESHEET = __DIR__ . '/../../assets/styles/app.css';

    private const string TOKENS = 'tokens';

    private const string ROOT = 'root';

    private const string DARK = 'dark';

    private const string DARK_BY_OS = 'dark by OS';

    private const string LIGHT = 'light';

    private const string TOKEN_PREFIX = '--color-';

    private const array BLOCK_PATTERNS = [
        self::TOKENS => '/^@theme \{(.*?)^\}/ms',
        self::ROOT => '/^:root \{(.*?)^\}/ms',
        self::DARK => '/^:root\[data-theme="dark"\] \{(.*?)^\}/ms',
        self::DARK_BY_OS => '/^@media \(prefers-color-scheme: dark\) \{\s*:root:not\(\[data-theme="light"\]\) \{(.*?)^    \}/ms',
    ];

    private const string CSS_COMMENT = '#/\*.*?\*/#s';

    private const float TEXT_CONTRAST = 4.5;

    private const float GRAPHIC_CONTRAST = 3.0;

    public function testColoursAppearOnlyInCustomPropertyDeclarations(): void
    {
        $css = (string)preg_replace(self::CSS_COMMENT, '', (string)file_get_contents(self::STYLESHEET));
        $lines = preg_grep('/#[0-9a-fA-F]{3,8}\b|rgba?\(|hsla?\(|hwb\(|oklch\(|oklab\(|lab\(|lch\(|color\(|color-mix\(|(?<![\w-])(white|black|red|green|blue|gray|grey|transparent|currentcolor|rebeccapurple)(?![\w-])/i', explode("\n", $css));
        $outside = preg_grep('/^\s*--[a-z-]+: /', (array)$lines, PREG_GREP_INVERT);

        self::assertSame([], array_values((array)$outside));
    }

    public function testTheDefaultPaletteIsOffSoOnlyTheTokensExist(): void
    {
        $css = (string)file_get_contents(self::STYLESHEET);
        self::assertSame(1, preg_match(self::BLOCK_PATTERNS[self::TOKENS], $css, $match));

        self::assertStringContainsString('--color-*: initial;', $match[1]);
    }

    public function testTheDefaultShadowsAreOffSoEveryShadowUsesTheShadowToken(): void
    {
        $css = (string)file_get_contents(self::STYLESHEET);
        self::assertSame(1, preg_match(self::BLOCK_PATTERNS[self::TOKENS], $css, $match));
        $tokens = $this->declarations(self::TOKENS);
        $shadows = array_filter($tokens, static fn (string $name): bool => str_starts_with($name, '--shadow-'), ARRAY_FILTER_USE_KEY);

        self::assertStringContainsString('--shadow-*: initial;', $match[1]);
        self::assertSame(['--shadow-sm', '--shadow-lg'], array_keys($shadows));

        foreach ($shadows as $value) {
            self::assertMatchesRegularExpression('/^(?:[^,]* var\(--color-shadow\)(?:, |$))+$/', $value);
        }
    }

    public function testBothDarkBlocksDefineTheSameValues(): void
    {
        self::assertSame($this->declarations(self::DARK), $this->declarations(self::DARK_BY_OS));
    }

    public function testEveryColourTokenHasADarkValueAndTheDarkBlocksAddNone(): void
    {
        $tokens = array_keys($this->colourTokens(self::TOKENS));
        $dark = array_keys($this->colourTokens(self::DARK));

        self::assertNotSame([], $tokens);
        self::assertSame($tokens, $dark);
    }

    public function testEachThemeSetsItsColorScheme(): void
    {
        self::assertSame('light', $this->declarations(self::ROOT)['color-scheme']);
        self::assertSame('dark', $this->declarations(self::DARK)['color-scheme']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function panelBadges(): iterable
    {
        foreach ([self::LIGHT, self::DARK] as $theme) {
            foreach (['.trust-band', '.evidence-kind'] as $selector) {
                yield "{$theme} {$selector}" => [$theme, $selector];
            }
        }
    }

    #[DataProvider('panelBadges')]
    public function testABadgeInTheAnswerCheckPanelStandsOutFromThePanel(string $theme, string $selector): void
    {
        $panel = $this->appliedTokens('.answer-check', 'bg');
        $badgeBorder = $this->appliedTokens($selector, 'border');
        $badgeBackground = $this->appliedTokens($selector, 'bg');
        $edge = $badgeBorder[0] ?? $badgeBackground[0] ?? '';
        $values = $this->colourTokens((self::LIGHT === $theme) ? self::TOKENS : self::DARK);
        $ratio = $this->contrast($values[self::TOKEN_PREFIX . $edge], $values[self::TOKEN_PREFIX . $panel[0]]);

        self::assertGreaterThanOrEqual(self::GRAPHIC_CONTRAST, $ratio, "{$theme}: the edge {$edge} of {$selector} on {$panel[0]} is {$ratio}");
    }

    public function testOnlyTheLabelOfAnEvidenceLinkIsUnderlined(): void
    {
        self::assertContains('no-underline', $this->appliedClasses('.evidence-link'));
        self::assertContains('underline', $this->appliedClasses('.evidence-label'));
        self::assertNotContains('underline', $this->appliedClasses('.evidence-kind'));
    }

    #[DataProvider('pairs')]
    public function testPairKeepsContrast(string $theme, string $foreground, string $background, float $minimum): void
    {
        $block = (self::LIGHT === $theme) ? self::TOKENS : self::DARK;
        $values = $this->colourTokens($block);
        $ratio = $this->contrast($values[self::TOKEN_PREFIX . $foreground], $values[self::TOKEN_PREFIX . $background]);

        self::assertGreaterThanOrEqual($minimum, $ratio, "{$theme}: {$foreground} on {$background} is {$ratio}");
    }

    /**
     * @return iterable<string, array{string, string, string, float}>
     */
    public static function pairs(): iterable
    {
        $text = [
            ['text', 'bg'], ['text', 'surface'], ['text', 'subtle'], ['text', 'correct-bg'], ['text', 'error-bg'],
            ['text', 'badge-bg'], ['text', 'overridden-bg'], ['text', 'disputed-bg'], ['text', 'excluded-bg'],
            ['text', 'cell-pass-bg'], ['text', 'cell-fail-bg'], ['text', 'accent-soft'], ['text', 'wrong-bg'],
            ['muted', 'bg'], ['muted', 'surface'], ['muted', 'subtle'], ['muted', 'correct-bg'], ['muted', 'error-bg'],
            ['accent', 'bg'], ['accent', 'surface'], ['accent', 'subtle'], ['accent', 'accent-soft'],
            ['on-accent', 'accent'], ['on-accent', 'accent-strong'],
            ['error-text', 'bg'], ['error-text', 'surface'], ['error-text', 'error-bg'], ['error-text', 'wrong-bg'],
            ['warn-text', 'bg'], ['warn-text', 'surface'], ['warn-text', 'correct-bg'], ['warn-text', 'error-bg'],
            ['stale-text', 'bg'], ['stale-text', 'surface'],
            ['correct-text', 'bg'], ['correct-text', 'surface'], ['correct-text', 'correct-bg'],
            ['on-correct', 'correct-line'], ['on-wrong', 'error-text'],
        ];
        $graphics = [
            ['focus', 'bg'], ['focus', 'surface'], ['focus', 'accent-soft'], ['correct-line', 'bg'],
            ['correct-line', 'surface'], ['correct-line', 'correct-bg'], ['error-text', 'bg'], ['error-text', 'surface'],
            ['bar-fail', 'surface'], ['bar-pass', 'surface'], ['bar-fail', 'subtle'], ['bar-pass', 'subtle'],
            ['bar-fail', 'bar-track'], ['bar-pass', 'bar-track'],
            ['control-border', 'bg'], ['control-border', 'surface'], ['accent', 'bg'], ['accent', 'surface'],
            ['warn-text', 'bg'], ['warn-text', 'surface'], ['text', 'surface'],
            ['trust-high', 'subtle'], ['trust-medium', 'subtle'], ['trust-low', 'subtle'],
            ['trust-high', 'bar-track'], ['trust-medium', 'bar-track'], ['trust-low', 'bar-track'],
            ['trust-high', 'surface'], ['trust-medium', 'surface'], ['trust-low', 'surface'],
        ];

        foreach ([self::LIGHT, self::DARK] as $theme) {
            foreach ($text as [$foreground, $background]) {
                yield "{$theme} text {$foreground} on {$background}" => [$theme, $foreground, $background, self::TEXT_CONTRAST];
            }

            foreach ($graphics as [$foreground, $background]) {
                yield "{$theme} graphic {$foreground} on {$background}" => [$theme, $foreground, $background, self::GRAPHIC_CONTRAST];
            }
        }
    }

    /**
     * @return list<string>
     */
    private function appliedClasses(string $selector): array
    {
        $css = (string)file_get_contents(self::STYLESHEET);
        $quoted = preg_quote($selector, '/');
        self::assertSame(1, preg_match("/^    {$quoted} \\{\\s*@apply ([^;]+);/m", $css, $match), "No @apply rule for {$selector}");

        return explode(' ', $match[1]);
    }

    /**
     * @return list<string>
     */
    private function appliedTokens(string $selector, string $utility): array
    {
        $colours = $this->colourTokens(self::TOKENS);
        $result = [];

        foreach ($this->appliedClasses($selector) as $class) {
            $name = substr($class, strlen($utility) + 1);

            if (str_starts_with($class, "{$utility}-") && isset($colours[self::TOKEN_PREFIX . $name])) {
                $result[] = $name;
            }
        }

        return $result;
    }

    /**
     * @return array<string, string>
     */
    private function colourTokens(string $block): array
    {
        return array_filter(
            $this->declarations($block),
            static fn (string $name): bool => str_starts_with($name, self::TOKEN_PREFIX),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * @return array<string, string>
     */
    private function declarations(string $block): array
    {
        $css = (string)file_get_contents(self::STYLESHEET);
        self::assertSame(1, preg_match(self::BLOCK_PATTERNS[$block], $css, $match), "No {$block} block");
        preg_match_all('/^\s*(--[a-z-]+|[a-z-]+): ([^;]+);/m', $match[1], $found, PREG_SET_ORDER);
        $result = [];

        foreach ($found as [, $name, $value]) {
            $result[$name] = $value;
        }

        return $result;
    }

    private function contrast(string $first, string $second): float
    {
        $lighter = max($this->luminance($first), $this->luminance($second));
        $darker = min($this->luminance($first), $this->luminance($second));

        return round(($lighter + 0.05) / ($darker + 0.05), 2);
    }

    private function luminance(string $hex): float
    {
        $digits = ltrim($hex, '#');
        $digits = (3 === strlen($digits)) ? preg_replace('/(.)/', '$1$1', $digits) : $digits;
        self::assertMatchesRegularExpression('/^[0-9a-f]{6}$/i', (string)$digits, "Not a hex colour: {$hex}");
        $channels = array_map(
            static function (string $pair): float {
                $channel = hexdec($pair) / 255;

                return (0.03928 >= $channel) ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
            },
            str_split((string)$digits, 2),
        );

        return (0.2126 * $channels[0]) + (0.7152 * $channels[1]) + (0.0722 * $channels[2]);
    }
}
