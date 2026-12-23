<?php

// RuntimeActorWire: the ingress contract of capability identity.runtime_actors (protocol/v2/README.md, "Runtime actors";
// docs/RUNTIME-ACTORS.md section 5). It validates the three runtime_actor_* payloads and the typed actor reference a
// context target or audience member may carry, mirroring runtime-actor-*.schema.json and actor-ref.schema.json. Every
// value is untrusted; a refusal ends the request through synth_protocol_fail() and nothing is stored. Without the
// capability nothing here accepts anything, so older clients see exactly the refusals they saw before.

declare(strict_types=1);

namespace Synth\Managers\NpcRegistration;

/** Validates runtime actor messages and typed references at the v2 ingress. */
final class RuntimeActorWire
{
    public const CAPABILITY = 'identity.runtime_actors';
    public const TYPES = ['runtime_actor_register', 'runtime_actor_retire', 'runtime_actor_sync'];
    public const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';

    private const FORM = '/^0x[Ff]{2}[0-9A-Fa-f]{6}$/D';
    private const PLUGIN = '/^[^\/\\\\]+\.(esm|esp|esl)$/Di';
    private const LOCAL = '/^[0-9A-Fa-f]{6}$/D';
    private const ACTOR_KEYS = ['runtime_actor_id', 'form_id', 'name'];
    private const ACTOR_OPTIONAL = ['previous_name', 'sex', 'race', 'base', 'template', 'fingerprint', 'claim_hint', 'spawn', 'gamets'];

    /** Whether typed references are accepted in the context payload being validated (set per event by the ingress). */
    private static bool $typedReferences = false;

    /** Whether an event negotiated the capability: v2, flat or vr, with turn ownership (the design's prerequisite). */
    public static function isSupported(array $event): bool
    {
        $capabilities = is_array($event['capabilities'] ?? null) ? $event['capabilities'] : [];

        return ($event['protocol_version'] ?? null) === 2 && in_array($event['runtime_variant'] ?? '', ['flat', 'vr'], true)
            && in_array(self::CAPABILITY, $capabilities, true) && in_array('dialogue.turn_ownership', $capabilities, true);
    }

    /** Whether an init is granted the capability (status `runtime_actors: true`). */
    public static function isAcknowledged(array $event): bool
    {
        return ($event['type'] ?? '') === 'init' && self::isSupported($event);
    }

    /** Called by the ingress for each event before its payload is validated. */
    public static function beginEvent(array $event): void
    {
        self::$typedReferences = ($event['type'] ?? '') === 'context' && self::isSupported($event);
    }

    /**
     * A context target or audience identity: the v1 identity, plus reference_kind and runtime_actor_id when the event
     * negotiated the capability. The base validator checks the v1 keys; the typed keys are checked here and kept.
     *
     * @param callable(array, string): array $base synth_protocol_validate_identity
     */
    public static function validateReference(mixed $value, string $field, callable $base): array
    {
        if (!self::$typedReferences || !is_array($value)
            || (!array_key_exists('reference_kind', $value) && !array_key_exists('runtime_actor_id', $value))) {
            return $base($value, $field);
        }
        $typed = array_intersect_key($value, ['reference_kind' => true, 'runtime_actor_id' => true]);
        $identity = $base(array_diff_key($value, $typed), $field);
        $kind = $typed['reference_kind'] ?? 'placed';
        if (!in_array($kind, ['placed', 'runtime_actor'], true)) {
            self::fail($field.'.reference_kind', 'invalid');
        }
        if ($kind === 'runtime_actor') {
            if (!is_string($typed['runtime_actor_id'] ?? null) || preg_match(self::UUID, $typed['runtime_actor_id']) !== 1) {
                self::fail($field.'.runtime_actor_id', 'invalid');
            }
            if (preg_match(self::FORM, $identity['form_id']) !== 1) {
                self::fail($field.'.form_id', 'runtime_prefix_required');
            }
        } elseif (array_key_exists('runtime_actor_id', $typed)) {
            self::fail($field.'.runtime_actor_id', 'unknown');
        }

        return array_replace($value, $identity, $typed);
    }

    /** Validates one runtime_actor_* payload; refuses (and exits) on the first problem. @return array<string, mixed> */
    public static function validatePayload(string $type, mixed $payload): array
    {
        if (!is_array($payload) || !self::validPlaythrough($payload['playthrough_id'] ?? null)) {
            self::fail('payload.playthrough_id', 'invalid_id');
        }
        if ($type === 'runtime_actor_register') {
            \synth_protocol_expect_exact_keys($payload, ['playthrough_id'], ['actor', 'actors'], 'payload');
            if (array_key_exists('actor', $payload) === array_key_exists('actors', $payload)) {
                self::fail('payload', 'actor_or_actors_required');
            }
            if (array_key_exists('actor', $payload)) {
                $payload['actor'] = self::actor($payload['actor'], 'payload.actor');
                return $payload;
            }
            $actors = $payload['actors'];
            if (!is_array($actors) || !array_is_list($actors) || $actors === [] || count($actors) > NpcRegistration::MAX_BATCH) {
                self::fail('payload.actors', 'invalid');
            }
            $ids = [];
            foreach ($actors as $index => $actor) {
                $actors[$index] = self::actor($actor, 'payload.actors.'.$index);
                if (isset($ids[$actors[$index]['runtime_actor_id']])) {
                    self::fail('payload.actors', 'duplicate');
                }
                $ids[$actors[$index]['runtime_actor_id']] = true;
            }
            $payload['actors'] = $actors;
            return $payload;
        }
        if ($type === 'runtime_actor_retire') {
            \synth_protocol_expect_exact_keys($payload, ['playthrough_id', 'runtime_actor_id', 'reason'], [], 'payload');
            if (!is_string($payload['runtime_actor_id']) || preg_match(self::UUID, $payload['runtime_actor_id']) !== 1) {
                self::fail('payload.runtime_actor_id', 'invalid');
            }
            if (!in_array($payload['reason'], NpcRegistration::RETIRE_REASONS, true)) {
                self::fail('payload.reason', 'invalid');
            }
            return $payload;
        }
        \synth_protocol_expect_exact_keys($payload, ['playthrough_id', 'actors'], [], 'payload');
        $actors = $payload['actors'];
        if (!is_array($actors) || !array_is_list($actors) || count($actors) > NpcRegistration::MAX_SYNC) {
            self::fail('payload.actors', 'invalid');
        }
        $ids = [];
        foreach ($actors as $index => $entry) {
            if (!is_array($entry) || array_is_list($entry) && $entry !== []) {
                self::fail('payload.actors.'.$index, 'object_required');
            }
            \synth_protocol_expect_exact_keys($entry, ['runtime_actor_id', 'form_id'], [], 'payload.actors.'.$index);
            if (!is_string($entry['runtime_actor_id']) || preg_match(self::UUID, $entry['runtime_actor_id']) !== 1
                || !is_string($entry['form_id']) || preg_match(self::FORM, $entry['form_id']) !== 1
                || isset($ids[$entry['runtime_actor_id']])) {
                self::fail('payload.actors.'.$index, 'invalid');
            }
            $ids[$entry['runtime_actor_id']] = true;
        }

        return $payload;
    }

    /** One registration entry. @return array<string, mixed> */
    private static function actor(mixed $actor, string $field): array
    {
        if (!is_array($actor) || array_is_list($actor)) {
            self::fail($field, 'object_required');
        }
        \synth_protocol_expect_exact_keys($actor, self::ACTOR_KEYS, self::ACTOR_OPTIONAL, $field);
        if (!is_string($actor['runtime_actor_id']) || preg_match(self::UUID, $actor['runtime_actor_id']) !== 1) {
            self::fail($field.'.runtime_actor_id', 'invalid');
        }
        if (!is_string($actor['form_id']) || preg_match(self::FORM, $actor['form_id']) !== 1) {
            self::fail($field.'.form_id', 'runtime_prefix_required');
        }
        foreach (['name', 'previous_name'] as $key) {
            if (array_key_exists($key, $actor) && !self::validName($actor[$key])) {
                self::fail($field.'.'.$key, 'invalid');
            }
        }
        if (array_key_exists('sex', $actor) && !in_array($actor['sex'], ['male', 'female', 'unknown'], true)) {
            self::fail($field.'.sex', 'invalid');
        }
        foreach (['race', 'base', 'template'] as $key) {
            if (array_key_exists($key, $actor)) {
                self::pluginRef($actor[$key], $field.'.'.$key);
            }
        }
        if (array_key_exists('fingerprint', $actor)
            && (!is_string($actor['fingerprint']) || preg_match('/^[0-9a-f]{64}$/D', $actor['fingerprint']) !== 1)) {
            self::fail($field.'.fingerprint', 'invalid');
        }
        if (array_key_exists('claim_hint', $actor)) {
            $hint = $actor['claim_hint'];
            if (!is_array($hint) || array_is_list($hint)) {
                self::fail($field.'.claim_hint', 'object_required');
            }
            \synth_protocol_expect_exact_keys($hint, ['last_form_id'], [], $field.'.claim_hint');
            if (!is_string($hint['last_form_id']) || preg_match(self::FORM, $hint['last_form_id']) !== 1) {
                self::fail($field.'.claim_hint.last_form_id', 'invalid');
            }
        }
        if (array_key_exists('spawn', $actor)) {
            $spawn = $actor['spawn'];
            if (!is_array($spawn) || array_is_list($spawn)) {
                self::fail($field.'.spawn', 'object_required');
            }
            \synth_protocol_expect_exact_keys($spawn, ['kind'], ['cell', 'worldspace', 'location'], $field.'.spawn');
            if (!in_array($spawn['kind'], NpcRegistration::SPAWN_KINDS, true)) {
                self::fail($field.'.spawn.kind', 'invalid');
            }
            foreach (['cell', 'worldspace', 'location'] as $key) {
                if (array_key_exists($key, $spawn)) {
                    self::pluginRef($spawn[$key], $field.'.spawn.'.$key);
                }
            }
        }
        if (array_key_exists('gamets', $actor)
            && (!is_int($actor['gamets']) || $actor['gamets'] < 0 || $actor['gamets'] > 9007199254740991)) {
            self::fail($field.'.gamets', 'invalid');
        }

        return $actor;
    }

    /** A {plugin, local_id} pair. */
    private static function pluginRef(mixed $value, string $field): void
    {
        if (!is_array($value) || array_is_list($value)) {
            self::fail($field, 'object_required');
        }
        \synth_protocol_expect_exact_keys($value, ['plugin', 'local_id'], [], $field);
        if (!is_string($value['plugin']) || strlen($value['plugin']) > 255 || preg_match(self::PLUGIN, $value['plugin']) !== 1
            || !is_string($value['local_id']) || preg_match(self::LOCAL, $value['local_id']) !== 1) {
            self::fail($field, 'invalid');
        }
    }

    /** 1 to 255 characters (schema maxLength counts characters), no control characters, not blank. */
    private static function validName(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '' && mb_check_encoding($value, 'UTF-8') && mb_strlen($value) <= 255
            && preg_match('/[\x00-\x1f\x7f]/', $value) !== 1;
    }

    private static function validPlaythrough(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $value) === 1;
    }

    /** @return never */
    private static function fail(string $field, string $issue): void
    {
        \synth_protocol_fail('invalid_payload', 422, [['field' => $field, 'issue' => $issue]]);
    }
}
