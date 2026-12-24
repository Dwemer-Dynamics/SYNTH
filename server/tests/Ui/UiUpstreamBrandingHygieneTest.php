<?php

declare(strict_types=1);

namespace Synth\Tests\Ui;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * P1-7 regression: user-facing Web UI templates and assets contain zero legacy upstream prefix tokens.
 */
final class UiUpstreamBrandingHygieneTest extends TestCase
{
    public function testUiTemplatesAndAssetsContainZeroLegacyUpstreamPrefixTokens(): void
    {
        $uiRoot = dirname(__DIR__, 2) . '/ui';
        $legacyPrefix = 'ch' . 'im-';
        $pattern = '/' . preg_quote($legacyPrefix, '/') . '/i';
        $hits = [];

        foreach (['templates', 'assets'] as $subdir) {
            $dir = $uiRoot . '/' . $subdir;
            self::assertDirectoryExists($dir);
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));
            foreach ($iterator as $file) {
                if (!$file->isFile()) {
                    continue;
                }
                $ext = strtolower($file->getExtension());
                if (!in_array($ext, ['twig', 'css', 'js', 'html'], true)) {
                    continue;
                }
                $content = (string) file_get_contents($file->getPathname());
                if (preg_match($pattern, $content) === 1) {
                    $hits[] = str_replace($uiRoot . '/', '', $file->getPathname());
                }
            }
        }

        self::assertSame([], $hits, 'Legacy upstream prefix tokens leaked into UI files: ' . implode(', ', $hits));
    }
}
