<?php

declare(strict_types=1);

namespace Synth\Managers\CharacterManager;

use Synth\Core\Entities\System\LlmConnector;
use Synth\Core\LlmDriver;
use Synth\Drivers\Llm\LlmWrapper;
use Synth\Managers\ConfigManager\ConfigManager;

/** Named models are opt-in. An absent key keeps the existing per-profile slot contract. */
final class ChatModes
{
    public static function supported(array $event): bool
    {
        return ($event['protocol_version'] ?? 1) === 2
            && in_array('control.menu', $event['capabilities'] ?? [], true)
            && in_array('control.chat_modes', $event['capabilities'] ?? [], true);
    }

    public static function validKey(mixed $key): bool
    {
        return is_string($key) && preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $key) === 1;
    }

    /** The dashboard and negotiated control ACK share the same credential-free projection. */
    public static function state(): array
    {
        $modes = LlmConnector::chatModes();
        $key = ConfigManager::shared()->get('conf', 'synth_chat_mode', '') ?? '';
        return [
            'selected' => $key === '' || $key === 'rotate' || isset($modes[$key]) ? $key : 'standard',
            'items' => array_map(static fn (array $row): array => [
                'key' => $row['mode_key'], 'name' => $row['name'], 'icon' => $row['icon'], 'color' => $row['color'],
            ], array_values($modes)),
        ];
    }

    public static function select(ConfigManager $config, string $key, ?object $db = null): void
    {
        if ($key !== '' && $key !== 'rotate' && (!self::validKey($key) || !isset(LlmConnector::chatModes($db)[$key]))) {
            throw new \DomainException('unknown_chat_mode');
        }
        if (!$config->set('conf', 'synth_chat_mode', $key)) {
            throw new \RuntimeException('control_write_failed');
        }
    }

    /** Pick once for the exchange. Rechat inherits the key, never a model-supplied connector id. */
    public static function exchange(array $event, ?object $db = null, ?LlmDriver $native = null): ?array
    {
        $control = $event['payload']['control'] ?? [];
        $key = $control['model_mode'] ?? null;
        if (!self::validKey($key) || !self::supported($event) || !in_array($event['type'], ['input_text', 'input_audio'], true)
            || ($control['mode'] ?? '') === 'NARRATOR') {
            return null;
        }
        if ($key !== 'rotate') {
            return ['key' => $key, 'rotated' => false];
        }
        // Admission and profile loading share one pick only on the same session and route.
        static $rotations = null;
        $rotations ??= new \WeakMap();
        $session = $db ?? \Synth\Bootstrap::db();
        $route = $native === null ? 'legacy' : 'native';
        $owner = [$event['session_id'], $event['generation'], $event['request_id']];
        $cached = $session === null ? null : ($rotations[$session][$route] ?? null);
        if (($cached['owner'] ?? null) === $owner) {
            return $cached['choice'];
        }
        $eligible = [];
        $decisions = parse_url(\Synth\Drivers\Llm\Drivers\JevDecisionsDriver::ENDPOINT);
        foreach (LlmConnector::chatModes($db) as $mode) {
            $id = (int) $mode['connector_id'];
            if (!$id || isset($eligible[$id]) || !$mode['in_rotation']) {
                continue;
            }
            $url = trim((string) $mode['url']);
            if (!\Synth\Core\DbManager\Connectors\LLMConnector::validEndpoint($url)) {
                continue;
            }
            $parts = parse_url($url);
            $model = strtolower(trim((string) $mode['model']));
            if ($model === '' || str_starts_with(ltrim($model, '~'), 'typesafe/jev-')
                || (strtolower($parts['host']) === $decisions['host'] && ($parts['path'] ?? '') === $decisions['path'])) {
                continue;
            }
            $supported = $native !== null
                ? $native->supports($mode)
                : LlmWrapper::hasLegacyConnector((string) $mode['driver']);
            if ($supported) {
                $eligible[$id] = $mode['mode_key'];
            }
        }
        $choice = ['key' => $eligible === [] ? 'standard' : $eligible[array_rand($eligible)], 'rotated' => true];
        if ($session !== null) {
            $rotations[$session] ??= [];
            $rotations[$session][$route] = ['owner' => $owner, 'choice' => $choice];
        }
        return $choice;
    }

    /** Respect each speaker's rotation opt-in. Standard inherits this profile's primary until explicitly assigned. */
    public static function connector(array $profile, array $choice, ?object $db = null): ?int
    {
        $modes = LlmConnector::chatModes($db);
        $key = $choice['key'];
        if ($choice['rotated']) {
            $metadata = $profile['metadata'] ?? [];
            if (is_string($metadata)) {
                $metadata = json_decode($metadata, true);
            }
            if (empty($modes[$key]['in_rotation'])
                || !filter_var($metadata['LLM_RANDOMIZER_ENABLED'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $key = 'standard';
            }
        }
        $id = $modes[$key]['connector_id'] ?? $modes['standard']['connector_id'] ?? $profile['llm_primary_id'] ?? null;
        return $id === null ? null : (int) $id;
    }

    /** The legacy path also honours the forced local-provider override. */
    public static function legacyConnector(array $profile, array $choice): ?int
    {
        return \LLMRandomizer::getConnectorIdForField(['id' => self::connector($profile, $choice)], 'id');
    }
}
