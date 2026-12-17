<?php

declare(strict_types=1);

namespace Synth\Managers\LibraryManager;

use Synth\Core\Entities\System\ItemDescriptionCustom;

/** Disconnected. Only the trusted session owner can attest a fresh base observation. */
final class ItemGameTextWriter
{
    /**
     * Bind the verifier to this immutable observation, session and locale. Return the current
     * generation and raw loaded_plugins list only for the exact observed base and generation, otherwise null.
     * Hold session ownership through commit. Never call the game or a provider under lock.
     *
     * @param \Closure(string,string,string,int):(?array{generation:int,plugins:array}) $verifiedPlugins
     */
    public static function store(
        string $owner,
        string $local,
        string $runtime,
        int $generation,
        string $name,
        string $text,
        \Closure $verifiedPlugins,
    ): bool {
        if (strlen($name) > 512 || strlen($text) > 4000 || mb_strlen($name, 'UTF-8') > 128
            || preg_match('/\S/u', $name) !== 1 || preg_match('/\S/u', $text) !== 1
            || preg_match('/[\x00-\x1f\x7f]/', $name) || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $text)) {
            return false;
        }

        $verify = static fn () => $verifiedPlugins($owner, $local, $runtime, $generation);
        $snapshot = $verify();
        if (($snapshot['generation'] ?? null) !== $generation || !is_array($snapshot['plugins'] ?? null)) {
            return false;
        }
        $current = static fn (): bool => $verify() === $snapshot;

        return ItemDescriptionCustom::insertGameText(
            $owner,
            $local,
            $name,
            $text,
            static fn (): bool => $current()
                && ItemDescriptionResolver::resolve($owner, $local, $runtime, $generation, $snapshot['generation'], $snapshot['plugins'])['eligible'],
            $current
        );
    }
}
