<?php

// The read view of one API key, shared or SYNTH-only. It never carries the secret (only a global key's masked preview): the
// secret is fetched server-side with ApiBadgeDao::secret().

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\Contracts\ApiKeyRef;

/** An API key as pages and connectors see it: a reference, a label, the provider and origin (shared keys), and whether a key is saved. */
final class ApiBadge
{
    /**
     * Holds the validated parts of one key; $revision is the shared revision, or 0 for a SYNTH-only key. $preview is a global
     * key's masked form (eight stars and its last four characters, as the API Keys page shows it), or ''.
     */
    public function __construct(
        private readonly ApiKeyRef $ref,
        private readonly string $label,
        private readonly string $provider,
        private readonly string $origin,
        private readonly int $revision,
        private readonly bool $hasKey,
        private readonly string $preview = '',
    ) {
    }

    /** The reference that names this key. */
    public function ref(): ApiKeyRef
    {
        return $this->ref;
    }

    /** The key's label. */
    public function label(): string
    {
        return $this->label;
    }

    /** 'shared' for a global key, 'local' for a SYNTH-only key. */
    public function store(): string
    {
        return $this->ref->store();
    }

    /** The shared provider ('openrouter', 'custom_openai', ...), or '' for a SYNTH-only key. */
    public function provider(): string
    {
        return $this->provider;
    }

    /** The one origin a shared key is bound to, or '' for a SYNTH-only key. */
    public function origin(): string
    {
        return $this->origin;
    }

    /** The shared revision (0 for a SYNTH-only key). */
    public function revision(): int
    {
        return $this->revision;
    }

    /** True when a usable secret is saved (a SYNTH-only key may be empty; a sealed shared key reads as empty). */
    public function hasKey(): bool
    {
        return $this->hasKey;
    }

    /** Quickstart (R13d): whether the provider's global key (by lower-case label, oldest first) holds a non-blank secret. */
    public static function presetConfigured(string $lowerLabel): bool
    {
        $row = (new \Synth\Core\DbManager\Dao\ApiKeyRowsDao(\Synth\Bootstrap::db()))->keyByLowerLabel($lowerLabel, true);

        return trim((string) ($row['api_key'] ?? '')) !== '';
    }

    /** Quickstart (R13d): writes the provider's global key, or a new global key named $label; false when refused. */
    public static function savePreset(string $lowerLabel, string $label, string $apiKey): bool
    {
        return (new \Synth\Core\DbManager\Dao\ApiKeyRowsDao(\Synth\Bootstrap::db()))->saveKeyForLowerLabel($lowerLabel, $label, $apiKey);
    }

    /** One fixed sentence when global keys cannot be stored, or ''. */
    public static function storeUnavailableMessage(): string
    {
        return \Synth\Core\DbManager\Dao\ApiKeyRowsDao::unavailableMessage();
    }

    /** The global key's masked form for the API Keys page, or ''. */
    public function preview(): string
    {
        return $this->preview;
    }

    /** The page/array form: ref (as 'id'), label, store, provider, origin, revision, configured; never the secret. */
    public function toArray(): array
    {
        return ['id' => $this->ref->toString(), 'store' => $this->store(), 'label' => $this->label, 'provider' => $this->provider,
            'origin' => $this->origin, 'revision' => $this->revision, 'configured' => $this->hasKey];
    }
}
