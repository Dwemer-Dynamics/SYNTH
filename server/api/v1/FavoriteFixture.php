<?php

// Private CLI fixture for one native Common membership operation.
declare(strict_types=1);

namespace Synth\Api\V1;

final class FavoriteFixture {
    // Keep the CLI fixture on the same guarded path as the native menu.
    public static function dispatch(): void {
        if (PHP_SAPI === 'cli') {
            require __DIR__ . '/settings/star.php';
        }
    }
}
