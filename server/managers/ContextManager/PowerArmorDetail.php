<?php

/**
 * Live player Power Armor telemetry depth, rendered as <power_armor_status> in NPC and narrator prompts
 * (context.power_armor_detail.v1).
 *
 * The game inspects the player's equipped Power Armor plates, durability (ExtraHealth), notable paint OMODs,
 * active Fusion Core charge (ActorValue::powerArmorBattery), and carried Fusion Cores (Fallout4.esm 0x00075FE4)
 * on the game thread (Flat and VR, ABI-verified) and sends it as context.power_armor_detail once init grants
 * power_armor_detail: true (protocol/v2/README.md). Stored nowhere in the database: read strictly from the current
 * turn's context snapshot, and emits zero prompt output when the player is not wearing Power Armor.
 */
declare(strict_types=1);

namespace Synth\Managers\ContextManager;

use DomainException;

final class PowerArmorDetail
{
    public const CAPABILITY = 'context.power_armor_detail.v1';
    public const MAX_LABEL_BYTES = 64;
    public const MAX_FUSION_CORES = 9999;
    public const MAX_PIECES = 6;

    private const SLOT_LABELS = [
        'helmet' => 'helmet',
        'torso' => 'torso',
        'left_arm' => 'left arm',
        'right_arm' => 'right arm',
        'left_leg' => 'left leg',
        'right_leg' => 'right leg',
    ];

    /** True for a v2 flat or VR init or context that listed the capability. */
    public static function isOffered(array $event): bool
    {
        return ($event['protocol_version'] ?? 1) === 2
            && in_array($event['runtime_variant'] ?? '', ['flat', 'vr'], true)
            && in_array(self::CAPABILITY, $event['capabilities'] ?? [], true);
    }

    /** A context may carry power_armor_detail only when the capability is offered. */
    public static function isAllowedOn(array $event): bool
    {
        return self::isOffered($event)
            && is_array($event['payload']['power_armor_detail'] ?? null);
    }

    /**
     * Checks the closed context.power_armor_detail shape (context.schema.json) and returns it unchanged.
     *
     * @throws DomainException invalid_power_armor_detail
     */
    public static function validate(mixed $value): array
    {
        $fail = static fn() => throw new DomainException('invalid_power_armor_detail');
        $allowedKeys = [
            'observation',
            'suit_model',
            'paint',
            'fusion_core_percent',
            'fusion_cores_carried',
            'equipped_pieces',
            'broken_pieces',
            'damaged_pieces',
        ];
        if (!is_array($value) || array_is_list($value)
            || array_diff(array_keys($value), $allowedKeys) !== []) {
            $fail();
        }
        foreach (['observation', 'equipped_pieces', 'broken_pieces', 'damaged_pieces'] as $required) {
            if (!array_key_exists($required, $value)) $fail();
        }

        if (!in_array($value['observation'], ['complete', 'partial'], true)) $fail();

        if (array_key_exists('suit_model', $value)) {
            if (!is_string($value['suit_model']) || $value['suit_model'] === ''
                || strlen($value['suit_model']) > self::MAX_LABEL_BYTES) {
                $fail();
            }
        }
        if (array_key_exists('paint', $value)) {
            if (!is_string($value['paint']) || $value['paint'] === ''
                || strlen($value['paint']) > self::MAX_LABEL_BYTES) {
                $fail();
            }
        }
        if (array_key_exists('fusion_core_percent', $value)) {
            if (!is_int($value['fusion_core_percent'])
                || $value['fusion_core_percent'] < 0 || $value['fusion_core_percent'] > 100) {
                $fail();
            }
        }
        if (array_key_exists('fusion_cores_carried', $value)) {
            if (!is_int($value['fusion_cores_carried'])
                || $value['fusion_cores_carried'] < 0 || $value['fusion_cores_carried'] > self::MAX_FUSION_CORES) {
                $fail();
            }
        }

        $equipped = $value['equipped_pieces'];
        if (!is_int($equipped) || $equipped < 0 || $equipped > self::MAX_PIECES) $fail();

        $broken = $value['broken_pieces'];
        $damaged = $value['damaged_pieces'];
        if (!is_array($broken) || !array_is_list($broken) || count($broken) > self::MAX_PIECES) $fail();
        if (!is_array($damaged) || !array_is_list($damaged) || count($damaged) > self::MAX_PIECES) $fail();

        $brokenSeen = [];
        foreach ($broken as $slot) {
            if (!is_string($slot) || !isset(self::SLOT_LABELS[$slot]) || isset($brokenSeen[$slot])) $fail();
            $brokenSeen[$slot] = true;
        }
        $damagedSeen = [];
        foreach ($damaged as $slot) {
            if (!is_string($slot) || !isset(self::SLOT_LABELS[$slot])
                || isset($damagedSeen[$slot]) || isset($brokenSeen[$slot])) {
                $fail();
            }
            $damagedSeen[$slot] = true;
        }

        if ($equipped + count($broken) > self::MAX_PIECES || count($damaged) > $equipped) {
            $fail();
        }

        return $value;
    }

    /**
     * Renders <power_armor_status> for the turn's context payload, or '' when absent or not in Power Armor.
     */
    public static function promptSection(?array $payload, string $playerName): string
    {
        if (!is_array($payload) || !isset($payload['power_armor_detail'])) return '';
        if (self::playerExplicitlyOutOfPowerArmor($payload)) return '';

        try {
            $detail = self::validate($payload['power_armor_detail']);
        } catch (DomainException) {
            return '';
        }

        $escape = static fn(string $text): string => htmlspecialchars(
            preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text) ?? $text,
            ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE,
            'UTF-8'
        );

        $who = $escape(trim($playerName) !== '' ? trim($playerName) : 'The player');

        $suitModelRaw = isset($detail['suit_model']) ? trim($detail['suit_model']) : '';
        if ($suitModelRaw === '') {
            $suitPhrase = 'Power Armor';
        } elseif (strcasecmp($suitModelRaw, 'Power Armor Frame') === 0) {
            $suitPhrase = 'a bare Power Armor Frame';
        } elseif (stripos($suitModelRaw, 'power armor') !== false) {
            $suitPhrase = $escape($suitModelRaw);
        } else {
            $suitPhrase = $escape($suitModelRaw) . ' Power Armor';
        }

        if (isset($detail['paint']) && trim($detail['paint']) !== '') {
            $suitPhrase .= ' (' . $escape(trim($detail['paint'])) . ' paint)';
        }

        $plateParts = [];
        $equipped = $detail['equipped_pieces'];
        $broken = $detail['broken_pieces'];
        $damaged = $detail['damaged_pieces'];

        if ($equipped === 0 && $broken === []) {
            $plateParts[] = '0/6 armor plates mounted';
        } else {
            $plateParts[] = "{$equipped}/6 armor plates intact";
        }

        if ($broken !== []) {
            $plateParts[] = 'broken ' . self::joinSlots($broken);
        }
        if ($damaged !== []) {
            $plateParts[] = 'heavily damaged ' . self::joinSlots($damaged);
        }

        $clauses = [implode(', ', $plateParts)];

        $hasPercent = array_key_exists('fusion_core_percent', $detail);
        $hasCarried = array_key_exists('fusion_cores_carried', $detail);
        if ($hasPercent || $hasCarried) {
            $notes = [];
            if ($hasPercent) {
                $pct = $detail['fusion_core_percent'];
                if ($pct === 0) {
                    $notes[] = 'depleted';
                } elseif ($pct <= 20) {
                    $notes[] = 'low power';
                }
            }
            if ($hasCarried) {
                $carried = $detail['fusion_cores_carried'];
                $spare = $carried > 0 ? max(0, $carried - 1) : 0;
                if ($spare === 0) {
                    $notes[] = 'no spare cores carried';
                } else {
                    $notes[] = $spare . ' spare ' . ($spare === 1 ? 'core' : 'cores') . ' carried';
                }
            }
            if ($hasPercent) {
                $coreClause = 'Fusion Core at ' . $detail['fusion_core_percent'] . '%';
                if ($notes !== []) {
                    $coreClause .= ' (' . implode(', ', $notes) . ')';
                }
                $clauses[] = $coreClause;
            } else {
                $clauses[] = ucfirst(implode(', ', $notes));
            }
        }

        $line = "{$who} is wearing {$suitPhrase}: " . implode('; ', $clauses) . '.';

        return "\n\n<power_armor_status>\n{$line}\n</power_armor_status>";
    }

    /** @param list<string> $slots */
    private static function joinSlots(array $slots): string
    {
        $labels = [];
        foreach ($slots as $slot) {
            if (isset(self::SLOT_LABELS[$slot])) {
                $labels[] = self::SLOT_LABELS[$slot];
            }
        }
        $count = count($labels);
        if ($count <= 1) return $labels[0] ?? '';
        if ($count === 2) return $labels[0] . ' and ' . $labels[1];
        $last = array_pop($labels);
        return implode(', ', $labels) . ', and ' . $last;
    }

    private static function playerExplicitlyOutOfPowerArmor(array $payload): bool
    {
        $player = $payload['player'] ?? null;
        $states = $payload['actor_states'] ?? null;
        if (!is_array($player) || !is_array($states)) return false;
        $playerForm = strtoupper(strval($player['form_id'] ?? ''));
        $playerPlugin = strtolower(strval($player['origin_plugin'] ?? ''));
        $playerPlaythrough = strval($player['playthrough_id'] ?? '');
        if ($playerForm === '' || $playerPlugin === '' || $playerPlaythrough === '') return false;

        foreach ($states as $state) {
            if (!is_array($state) || !is_array($state['actor'] ?? null)) continue;
            $actor = $state['actor'];
            if (strtoupper(strval($actor['form_id'] ?? '')) === $playerForm
                && strtolower(strval($actor['origin_plugin'] ?? '')) === $playerPlugin
                && strval($actor['playthrough_id'] ?? '') === $playerPlaythrough) {
                return ($state['in_power_armor'] ?? null) === false;
            }
        }
        return false;
    }
}
