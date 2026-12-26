<?php

declare(strict_types=1);

namespace Synth\Tests\Ui;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class NavPlaythroughScopeTest extends TestCase
{
    public function testPlaythroughRoleplayTabsAreMarkedScopedInNav(): void
    {
        $nav = require dirname(__DIR__, 2) . '/ui/nav.php';
        $playthroughSection = null;
        foreach ($nav['synth'] as $section) {
            if (($section['key'] ?? null) === 'playthrough') {
                $playthroughSection = $section;
                break;
            }
        }
        self::assertNotNull($playthroughSection, 'Playthrough section must exist in nav.php.');

        $scopedKeys = [];
        $unscopedKeys = [];
        foreach ($playthroughSection['items'] as $item) {
            if (!empty($item['scoped'])) {
                $scopedKeys[] = $item['key'];
            } else {
                $unscopedKeys[] = $item['key'];
            }
        }

        self::assertSame(
            ['events', 'responselog', 'memory', 'diaries', 'bardsongs', 'backgroundlife', 'pipvision'],
            $scopedKeys
        );
        self::assertSame(['home', 'player'], $unscopedKeys);

        // Non-playthrough sections must not be marked scoped.
        foreach ($nav['synth'] as $section) {
            if (($section['key'] ?? null) === 'playthrough') {
                continue;
            }
            foreach ($section['items'] as $item) {
                self::assertEmpty($item['scoped'] ?? false, 'Non-playthrough tab should not be scoped: ' . $item['key']);
            }
        }
    }

    public function testTopNavAndSubNavPropagatePlaythroughScopeOnlyToScopedTabs(): void
    {
        $uiDir = dirname(__DIR__, 2) . '/ui';
        $nav = require $uiDir . '/nav.php';
        $twig = new Environment(new FilesystemLoader($uiDir . '/templates'), ['strict_variables' => false]);

        $context = [
            'nav' => $nav,
            'nav_menu' => 'world',
            'nav_current' => 'events',
            'ui_base_path' => '/ui',
            'scope_query' => '&playthrough=pt-save-42',
            'synth_dev_build' => false,
            'distro_assistant' => ['enabled' => false],
        ];

        $topHtml = $twig->render('components/top-nav.twig', $context);
        $subHtml = $twig->render('components/synth-nav.twig', $context);

        foreach ([$topHtml, $subHtml] as $html) {
            // Scoped Playthrough tabs preserve the selected playthrough query parameter.
            self::assertStringContainsString('/ui/?section=roleplay&amp;tab=events&amp;playthrough=pt-save-42', $html);
            self::assertStringContainsString('/ui/?section=roleplay&amp;tab=backgroundlife&amp;playthrough=pt-save-42', $html);
            self::assertStringContainsString('/ui/?section=roleplay&amp;tab=pipvision&amp;playthrough=pt-save-42', $html);
            self::assertStringContainsString('/ui/?section=roleplay&amp;tab=diaries&amp;playthrough=pt-save-42', $html);

            // Unscoped tabs (Home, Player, SYNTH NPCs) do NOT append the playthrough query parameter.
            self::assertStringNotContainsString('/ui/?section=home&amp;playthrough=pt-save-42', $html);
            self::assertStringNotContainsString('/ui/configuration?tab=player&amp;playthrough=pt-save-42', $html);
            self::assertStringNotContainsString('/ui/configuration?tab=npc&amp;playthrough=pt-save-42', $html);
        }
    }

    public function testShellTemplateSuppressesNavigationAndSearchWhenEmbedded(): void
    {
        $uiDir = dirname(__DIR__, 2) . '/ui';
        $nav = require $uiDir . '/nav.php';
        $twig = new Environment(new FilesystemLoader($uiDir . '/templates'), ['strict_variables' => false]);

        $baseContext = [
            'nav' => $nav,
            'nav_menu' => 'playthrough',
            'nav_current' => 'player',
            'app_base_path' => '',
            'ui_base_path' => '/ui',
            'synth_theme_href' => '/ui/css/synth-theme.css',
            'distro_home_url' => 'http://127.0.0.1:8081/Dwemer-Dashboard/index.php',
            'scope_query' => '',
            'synth_dev_build' => false,
            'distro_assistant' => ['enabled' => false],
        ];

        $embeddedHtml = $twig->render('layouts/shell.twig', $baseContext + ['embedded' => true]);
        self::assertStringNotContainsString('class="synth-top-nav"', $embeddedHtml);
        self::assertStringNotContainsString('assets/top-nav.js', $embeddedHtml);
        self::assertStringNotContainsString('st-nav-search', $embeddedHtml);
        self::assertStringContainsString('id="main-content"', $embeddedHtml);

        $normalHtml = $twig->render('layouts/shell.twig', $baseContext + ['embedded' => false]);
        self::assertStringContainsString('assets/top-nav.js', $normalHtml);
        self::assertStringContainsString('st-nav-search', $normalHtml);
    }
}
