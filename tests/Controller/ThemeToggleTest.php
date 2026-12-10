<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ThemeToggleTest extends WebTestCase
{
    // AssetMapper serves the files under /assets/ with a content hash in the name.
    private const string THEME_SCRIPT = 'head script[src^="/assets/js/theme-"][src$=".js"]';

    private const string MENU_SCRIPT = 'head script[src^="/assets/js/menus-"][src$=".js"]';

    private const string STYLESHEET = 'head link[rel="stylesheet"][href^="/assets/styles/app-"][href$=".css"]';

    public function testTheThemeScriptLoadsBlockingInTheHeadBeforeTheStylesheet(): void
    {
        $client = self::createClient();
        $crawler = $client->request('GET', '/login');

        self::assertResponseIsSuccessful();
        $script = $crawler->filter(self::THEME_SCRIPT);
        self::assertCount(1, $script);
        self::assertNull($script->attr('defer'));
        self::assertNull($script->attr('async'));
        $headTags = $crawler->filter('head script, head link[rel="stylesheet"]')->each(static fn ($node): string => (string)($node->attr('src') ?? $node->attr('href')));
        self::assertSame($script->attr('src'), $headTags[0]);
    }

    public function testTheStylesheetAndTheMenuScriptAreVersionedFilesOfTheAssetMapper(): void
    {
        $client = self::createClient();
        $crawler = $client->request('GET', '/login');

        self::assertCount(1, $crawler->filter(self::STYLESHEET));
        $menus = $crawler->filter(self::MENU_SCRIPT);
        self::assertCount(1, $menus);
        self::assertNotNull($menus->attr('defer'));
    }

    public function testTheSwitchIsAGroupOfPlainButtonsHiddenUntilTheScriptRuns(): void
    {
        $client = self::createClient();
        $crawler = $client->request('GET', '/login');

        self::assertSelectorExists('header [role="group"][data-theme-switch][hidden]');
        $choices = $crawler->filter('[data-theme-switch] button[type="button"][aria-pressed="false"]')->each(static fn ($node): string => (string)$node->attr('data-theme-choice'));
        self::assertSame(['system', 'light', 'dark'], $choices);
        self::assertSelectorNotExists('[style]');
        self::assertSelectorNotExists('[onclick]');
        self::assertSelectorNotExists('script:not([src])');
    }
}
