<?php

declare(strict_types=1);

namespace Synth\Tests\ServerStatus;

use PHPUnit\Framework\TestCase;
use Synth\Managers\Notification\NotifyConfig;

require_once dirname(__DIR__, 2) . '/workers/Supervisor/Native/background_processor.php';

/**
 * Verifies SYNTH's dedicated 8110-8119 default port allocation and environment overrides.
 */
final class DefaultPortsTest extends TestCase
{
    public function testNotifyConfigDefaultsAndOverrides(): void
    {
        self::assertSame(8111, NotifyConfig::DEFAULT_PORT);
        self::assertSame(8112, NotifyConfig::DEFAULT_INTERNAL_PORT);

        $origPort = getenv('SYNTH_NOTIFY_PORT');
        $origInternal = getenv('SYNTH_NOTIFY_INTERNAL_PORT');
        try {
            putenv('SYNTH_NOTIFY_PORT');
            putenv('SYNTH_NOTIFY_INTERNAL_PORT');
            self::assertSame(8111, NotifyConfig::port());
            self::assertSame(8112, NotifyConfig::internalPort());

            putenv('SYNTH_NOTIFY_PORT=8191');
            putenv('SYNTH_NOTIFY_INTERNAL_PORT=8192');
            self::assertSame(8191, NotifyConfig::port());
            self::assertSame(8192, NotifyConfig::internalPort());

            putenv('SYNTH_NOTIFY_PORT=80');
            putenv('SYNTH_NOTIFY_INTERNAL_PORT=invalid');
            self::assertSame(8111, NotifyConfig::port());
            self::assertSame(8112, NotifyConfig::internalPort());
        } finally {
            putenv($origPort === false ? 'SYNTH_NOTIFY_PORT' : 'SYNTH_NOTIFY_PORT=' . $origPort);
            putenv($origInternal === false ? 'SYNTH_NOTIFY_INTERNAL_PORT' : 'SYNTH_NOTIFY_INTERNAL_PORT=' . $origInternal);
        }
    }

    public function testBackgroundProcessorAndHealthDefaults(): void
    {
        $origBg = getenv('SYNTH_BACKGROUND_PORT');
        try {
            putenv('SYNTH_BACKGROUND_PORT');
            self::assertSame(8113, \synthBackgroundProcessorPort());

            putenv('SYNTH_BACKGROUND_PORT=8193');
            self::assertSame(8193, \synthBackgroundProcessorPort());

            putenv('SYNTH_BACKGROUND_PORT=99999');
            self::assertSame(8113, \synthBackgroundProcessorPort());
        } finally {
            putenv($origBg === false ? 'SYNTH_BACKGROUND_PORT' : 'SYNTH_BACKGROUND_PORT=' . $origBg);
        }

        $healthSource = (string) file_get_contents(dirname(__DIR__, 2) . '/health.php');
        self::assertStringContainsString("'background_port' => 8113,", $healthSource);
    }
}
