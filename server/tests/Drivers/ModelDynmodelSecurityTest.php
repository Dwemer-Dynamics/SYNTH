<?php

declare(strict_types=1);

namespace Synth\Tests\Drivers;

use PHPUnit\Framework\TestCase;
use Synth\Bootstrap;

require_once dirname(__DIR__, 2) . '/drivers/llm/Native/model_dynmodel.php';

/**
 * P1-5 regression: model_dynmodel.php uses @chmod($file, 0664) after file_put_contents,
 * sanitizes active_profile, and never invokes shell_exec or 0777 permissions.
 */
final class ModelDynmodelSecurityTest extends TestCase
{
    public function testModelDynmodelHasZeroShellCallsAndUsesSafePermissions(): void
    {
        $source = (string) file_get_contents(
            dirname(__DIR__, 2) . '/drivers/llm/Native/model_dynmodel.php'
        );
        self::assertStringNotContainsString('shell_exec', $source);
        self::assertStringNotContainsString('0777', $source);
        self::assertStringContainsString('@chmod($file, 0664)', $source);

        $previousProfile = Bootstrap::has('active_profile') ? Bootstrap::config('active_profile') : null;
        $hadPrevious = Bootstrap::has('active_profile');
        $writtenPath = null;
        try {
            Bootstrap::set('active_profile', '../../evil;touch /tmp/pwn_dynmodel');
            $slug = \DMactiveProfileSlug();
            self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $slug);
            self::assertStringNotContainsString('/', $slug);
            self::assertStringNotContainsString(';', $slug);

            \DMsetCurrentModel('openrouterjson');
            $writtenPath = dirname(__DIR__, 2) . '/data/CurrentModel_' . $slug . '.json';
            self::assertFileExists($writtenPath);
            self::assertSame('"openrouterjson"', file_get_contents($writtenPath));
            self::assertSame(0664, fileperms($writtenPath) & 0777);
            self::assertFileDoesNotExist('/tmp/pwn_dynmodel');
        } finally {
            if ($writtenPath !== null) {
                @unlink($writtenPath);
            }
            if ($hadPrevious) {
                Bootstrap::set('active_profile', $previousProfile);
            } else {
                Bootstrap::forget('active_profile');
            }
        }
    }
}
