<?php

/**
 * Resolves music provider API keys without modifying frozen shared migrations.
 *
 * Rules:
 * - ace: never looks up or sends a key.
 * - eleven: shared provider 'elevenlabs' (origin https://api.elevenlabs.io:443), else unique SYNTH-only core_api_badge.
 * - suno: shared provider 'sunoapi' OR shared 'custom_openai' pinned to https://apibox.erweima.ai:443, else unique SYNTH-only key.
 * - minimax: shared provider 'fal' OR shared 'custom_openai' pinned to https://fal.run:443, else unique SYNTH-only key.
 * Ambiguous (>1 matching) keys always refuse fail-closed.
 */
declare(strict_types=1);

namespace Synth\Managers\Music;

use Closure;
use RuntimeException;
use Synth\Core\Contracts\ApiKeyRef;
use Synth\Core\DbManager\Dao\ApiBadgeDao;
use Throwable;

final class MusicKeyResolver
{
    public const ELEVEN_ORIGIN = 'https://api.elevenlabs.io:443';
    public const SUNO_ORIGIN = 'https://apibox.erweima.ai:443';
    public const MINIMAX_ORIGIN = 'https://fal.run:443';

    private const LOCAL_LABELS = [
        'eleven' => ['elevenlabs', '11labs', 'eleven'],
        'suno' => ['sunoapi', 'suno'],
        'minimax' => ['fal.ai', 'fal', 'minimax', 'minimax music'],
    ];

    /** @var (Closure(): list<array<string, string>>)|null */
    private static ?Closure $rowsProvider = null;

    /** Test seam: inject static key rows (or null to restore ApiBadgeDao reads). */
    public static function setRowsProvider(?Closure $provider): void
    {
        self::$rowsProvider = $provider;
    }

    /**
     * Resolve one API key for $driver before any billed lyric or music call.
     * Returns '' for 'ace' without touching any key store.
     *
     * @throws RuntimeException When no unique matching key exists or matches are ambiguous.
     */
    public static function resolve(string $driver): string
    {
        if ($driver === 'ace') {
            return '';
        }
        $secret = self::findUniqueSecret($driver);
        if ($secret === null || trim($secret) === '') {
            throw new RuntimeException('Configure one matching music key in Global API Keys.');
        }

        return $secret;
    }

    /**
     * Metadata-only availability check for the connector editor. Never returns secrets or makes network calls.
     *
     * @param array<string, mixed> $row
     */
    public static function keyStatus(array $row): string
    {
        $driver = is_string($row['driver'] ?? null) ? $row['driver'] : '';
        $conversion = is_string($row['conversion'] ?? null) ? $row['conversion'] : 'off';

        if (!in_array($driver, ['eleven', 'suno', 'minimax', 'ace'], true)) {
            return 'No key saved';
        }

        if ($driver !== 'ace') {
            try {
                if (self::findUniqueSecret($driver) === null) {
                    return 'No key saved';
                }
            } catch (Throwable) {
                return 'No key saved';
            }
        }

        if ($conversion === 'eleven') {
            try {
                if (self::findUniqueSecret('eleven') === null) {
                    return 'Check ElevenLabs key';
                }
            } catch (Throwable) {
                return 'Check ElevenLabs key';
            }
        }

        if ($driver === 'ace') {
            return 'No key needed';
        }

        return 'Global key linked';
    }

    /**
     * Normalize an origin URL to lowercase scheme://host:port (defaulting https to :443).
     */
    public static function normalizeOrigin(string $origin): string
    {
        $trimmed = trim($origin);
        if ($trimmed === '') {
            return '';
        }
        $parts = parse_url($trimmed);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }
        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : ($scheme === 'http' ? 80 : 0));
        if ($port < 1 || $port > 65535) {
            return '';
        }

        return "{$scheme}://{$host}:{$port}";
    }

    /**
     * Find a unique non-empty secret for $driver (shared store first, then SYNTH-only fallback).
     * Throws on ambiguous multiple matches; returns null when zero keys match.
     */
    private static function findUniqueSecret(string $driver): ?string
    {
        if (!isset(self::LOCAL_LABELS[$driver])) {
            throw new RuntimeException('Unknown music provider.');
        }

        $rows = self::loadRows();
        $sharedMatches = [];
        $localMatches = [];

        foreach ($rows as $row) {
            $secret = trim((string) ($row['secret'] ?? ''));
            if ($secret === '') {
                continue;
            }
            $store = (string) ($row['store'] ?? '');
            if ($store === ApiKeyRef::SHARED) {
                if (self::matchesSharedRow($driver, $row)) {
                    $sharedMatches[] = $secret;
                }
            } elseif ($store === ApiKeyRef::LOCAL) {
                $label = strtolower(trim((string) ($row['label'] ?? '')));
                if (in_array($label, self::LOCAL_LABELS[$driver], true)) {
                    $localMatches[] = $secret;
                }
            }
        }

        if (count($sharedMatches) > 1) {
            throw new RuntimeException('Multiple matching music keys configured; keep one active key.');
        }
        if (count($sharedMatches) === 1) {
            return $sharedMatches[0];
        }
        if (count($localMatches) > 1) {
            throw new RuntimeException('Multiple matching music keys configured; keep one active key.');
        }

        return $localMatches[0] ?? null;
    }

    /**
     * @param array<string, string> $row
     */
    private static function matchesSharedRow(string $driver, array $row): bool
    {
        $provider = strtolower(trim((string) ($row['provider'] ?? '')));
        $origin = self::normalizeOrigin((string) ($row['origin'] ?? ''));

        return match ($driver) {
            'eleven' => $provider === 'elevenlabs' && ($origin === '' || $origin === self::ELEVEN_ORIGIN),
            'suno' => $provider === 'sunoapi'
                || ($provider === 'custom_openai' && $origin === self::SUNO_ORIGIN),
            'minimax' => $provider === 'fal'
                || ($provider === 'custom_openai' && $origin === self::MINIMAX_ORIGIN),
            default => false,
        };
    }

    /** @return list<array<string, string>> */
    private static function loadRows(): array
    {
        if (self::$rowsProvider !== null) {
            return (self::$rowsProvider)();
        }
        $db = \Synth\Bootstrap::db();
        if (!is_object($db)) {
            return [];
        }

        return (new ApiBadgeDao($db))->listWithSecrets();
    }
}
