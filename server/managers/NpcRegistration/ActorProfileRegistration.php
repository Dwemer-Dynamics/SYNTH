<?php

// ActorProfileRegistration: the `actor_profile` game-data record. It makes sure the named NPC has a character row, stores the
// profile, SPECIAL, skills, stats, equipment, factions and reputation in the character metadata, and applies the enabled
// profile rules only at insertion; /api/v1/npc/add reaches it through GameDataRecords.
// The bridge helpers it uses (cleanBridgeString, the metadata builders) are shared with the other
// game data record types in ListenerManager/Native/game_data_records.php and stay there.

declare(strict_types=1);

namespace Synth\Managers\NpcRegistration;

use Logger;

/** Handles one actor_profile record. */
final class ActorProfileRegistration
{
    private static function hasNonEmptyEquipment(array $equipment): bool
    {
        foreach ($equipment as $item) {
            if (!is_array($item)) {
                if (trim((string)$item) !== '') {
                    return true;
                }
                continue;
            }

            $name = trim((string)($item['name'] ?? ''));
            $baseid = trim((string)($item['baseid'] ?? ''));
            if ($name !== '' || $baseid !== '') {
                return true;
            }
        }

        return false;
    }

    // Check all supplied references before any cast or write. Keep the first spelling for legacy lookups.
    public static function resolveReference(array $references, bool $bridge = false): string
    {
        $selected = '';
        $key = null;
        foreach ($references as $reference) {
            if ($reference === null) {
                continue;
            }
            if ((!is_string($reference) && !is_int($reference)) || str_contains((string) $reference, "\0")) {
                throw new \InvalidArgumentException('Invalid legacy NPC reference.');
            }
            $value = $bridge ? \cleanBridgeString($reference) : trim((string) $reference);
            if ($value === '') {
                continue;
            }
            $candidate = preg_match('/^(?:0x)?([a-f0-9]{1,8})$/iD', $value, $match)
                ? str_pad(strtoupper($match[1]), 8, '0', STR_PAD_LEFT) : $value;
            if ($key !== null && $candidate !== $key) {
                throw new \InvalidArgumentException('Conflicting legacy NPC references.');
            }
            $key = $candidate;
            if ($selected === '') {
                $selected = $value;
            }
        }

        return $selected;
    }

    private static function flattenFields(array $data): array
    {
        $identity = is_array($data['identity'] ?? null) ? $data['identity'] : [];
        $special = is_array($data['special'] ?? null) ? $data['special'] : [];
        $skills = is_array($data['skills'] ?? null) ? $data['skills'] : [];
        $stats = is_array($data['stats'] ?? null) ? $data['stats'] : [];

        $fields = [
            'refid' => self::resolveReference([$data['refid'] ?? null, $identity['refid'] ?? null], true),
            'baseid' => \firstNonEmptyString([$data['baseid'] ?? '', $identity['baseid'] ?? '']),
            'gender' => \firstNonEmptyString([$data['gender'] ?? '', $identity['gender'] ?? '']),
            'race' => \firstNonEmptyString([$data['race'] ?? '', $identity['race'] ?? '']),
            'voice' => \firstNonEmptyString([$data['voiceid'] ?? '', $identity['voiceid'] ?? '', $identity['voice'] ?? '']),
            'voice_formid' => \firstNonEmptyString([$data['voice_formid'] ?? '', $identity['voice_formid'] ?? '']),
            'voice_name' => \firstNonEmptyString([$data['voice_name'] ?? '', $identity['voice_name'] ?? '']),
        ];

        foreach (['strength', 'perception', 'endurance', 'charisma', 'intelligence', 'agility', 'luck'] as $key) {
            if (array_key_exists($key, $special)) {
                $fields[$key] = $special[$key];
            }
        }

        foreach ([
            'barter', 'energy_weapons', 'explosives', 'guns', 'lockpick', 'medicine',
            'melee_weapons', 'repair', 'science', 'sneak', 'speech', 'survival', 'unarmed'
        ] as $key) {
            if (array_key_exists($key, $skills)) {
                $fields[$key] = $skills[$key];
            }
        }

        foreach (['level', 'health', 'health_max', 'action_points', 'action_points_max', 'scale', 'xp', 'karma'] as $key) {
            if (array_key_exists($key, $stats)) {
                $fields[$key] = $stats[$key];
            }
        }

        if (!empty($data['factions'])) {
            $fields['factions'] = $data['factions'];
        }
        if (!empty($data['reputation'])) {
            $fields['reputation'] = $data['reputation'];
        }

        return array_filter($fields, static function ($value) {
            return !(is_string($value) && trim($value) === '');
        });
    }

    private static function sanitizePayload(array $data): array
    {
        $allowed = [
            'schema', 'type', 'actor_name', 'actor_type', 'identity', 'special',
            'skills', 'stats', 'equipment', 'factions', 'reputation', 'source',
            'refid', 'baseid', 'timestamp', 'gamets',
        ];

        $profile = [];
        foreach ($allowed as $key) {
            if (array_key_exists($key, $data)) {
                $profile[$key] = \cleanBridgePayloadValue($data[$key]);
            }
        }
        $profile['schema'] = trim((string)($profile['schema'] ?? '')) !== ''
            ? $profile['schema']
            : 'synth.actor_profile.v1';
        $profile['updated_at'] = time();
        return $profile;
    }

    // The faction names a profile rule's faction pattern is tested against: reported names (ranked members only) and the
    // stored names of the reported faction FormIDs. The rules ladder tests stored NPCs with these names too.
    public static function ruleFactionNames(array $factions): array
    {
        $db = \Synth\Bootstrap::db();
        $factionNames = [];
        $factionFormIds = [];
        foreach ($factions as $faction) {
            if (!is_array($faction) || intval($faction['rank'] ?? -1) < 0) {
                continue;
            }
            $name = \cleanBridgeString($faction['name'] ?? '');
            if ($name !== '' && strcasecmp($name, 'Unknown Faction') !== 0) {
                $factionNames[] = $name;
            }
            $formId = \synthNormalizeHexIdentifier($faction['formid'] ?? '', 8);
            if ($formId !== '') {
                $factionFormIds[] = $formId;
            }
        }

        $factionFormIds = array_values(array_unique($factionFormIds));
        if (!empty($factionFormIds)) {
            foreach (\Synth\Core\DbManager\Dao\FactionDao::current($db)->nameRowsByExactFormIds($factionFormIds) as $factionRow) {
                $name = trim((string)($factionRow['name'] ?? ''));
                if ($name !== '') {
                    $factionNames[] = $name;
                }
            }
        }

        return array_values(array_unique($factionNames));
    }

    private static function applyRules(array $currentData, array $data, \Synth\Core\DbManager\Characters\NpcMaster $npcMaster): void
    {
        $db = \Synth\Bootstrap::db();
        $factionNames = self::ruleFactionNames(is_array($data['factions'] ?? null) ? $data['factions'] : []);

        $mods = is_array($data['mods'] ?? null)
            ? array_values(array_filter(
                array_map(static fn($mod) => trim((string)$mod), $data['mods']),
                static fn($mod) => $mod !== ''
            ))
            : [];
        $rules = \Synth\Core\DbManager\Dao\NpcProfileRuleDao::current($db)->matching((string)($currentData['npc_name'] ?? ''), (string)($currentData['race'] ?? ''),
            (string)($currentData['gender'] ?? ''), (string)($currentData['base'] ?? ''), $factionNames, $mods);

        if (empty($rules)) {
            return;
        }

        $metadata = json_decode((string)($currentData['metadata'] ?? ''), true);
        if (!is_array($metadata)) {
            $metadata = [];
        }
        // Keep legacy action order. For assignment the first priority wins, with the lowest ID at that priority.
        $winner = null;
        foreach ($rules as $rule) {
            if (!empty($rule['profile']) && ($winner === null
                || (int) $rule['priority'] > (int) $winner['priority']
                || ((int) $rule['priority'] === (int) $winner['priority'] && (int) $rule['id'] < (int) $winner['id']))) {
                $winner = $rule;
            }
            $actions = json_decode((string)($rule['action'] ?? ''), true);
            if (!is_array($actions)) {
                continue;
            }
            foreach ($actions as $key => $value) {
                if (in_array($key, ['id', 'actor_identity_id', 'npc_name', 'md5', 'refid', 'base'], true)) {
                    continue;
                }
                if ($key === 'metadata' && is_array($value)) {
                    $metadata = array_merge($metadata, $value);
                } else {
                    $currentData[$key] = $value;
                }
            }
        }

        if ($winner !== null) {
            $currentData['profile_id'] = (int) $winner['profile'];
        }
        $currentData['metadata'] = json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($npcMaster->updateByArray($currentData) === false) {
            throw new \RuntimeException('Unable to apply NPC profile rules.');
        }
        Logger::info("[PROFILE_RULES] Applied " . count($rules) . " rule(s) to {$currentData['npc_name']}");
    }

    public static function handle(array $data, \Synth\Core\DbManager\Characters\NpcMaster $npcMaster): void
    {
        $actorName = \cleanBridgeString($data['actor_name'] ?? '');
        $actorType = \cleanBridgeString($data['actor_type'] ?? '');
        if ($actorName === '' || $actorType === 'player') {
            return;
        }

        require_once dirname(__DIR__).'/CharacterManager/Native/synth_npc_identity.php';
        if ($actorName === 'The Narrator' || \synth_npc_native_request()) {
            return;
        }
        $npcId = \Synth\Bootstrap::db()->withManagementTransaction(
            static fn(): int => self::register($actorName, $data, $npcMaster)
        );
        if (is_int($npcId) && $npcId > 0) {
            self::seedSentiments($npcId);
        }
    }

    // Seed NPC -> NPC start sentiments from bio seeds after registration commits; never breaks registration.
    private static function seedSentiments(int $npcId): void
    {
        try {
            $db = \Synth\Bootstrap::db();
            if (!is_object($db)) {
                return;
            }
            $playthroughId = \Synth\Core\DbManager\Dao\NpcSentimentDao::current($db)->activePlaythroughId();
            if ($playthroughId === null) {
                return;
            }
            \Synth\Managers\SentimentManager\SentimentSeeds::seedAround(
                \Synth\Managers\ConfigManager\ConfigManager::forSession($db),
                $playthroughId,
                $npcId,
                $db
            );
        } catch (\Throwable $exception) {
            Logger::warn("[gamedata.php] Sentiment seeds of NPC {$npcId} not written: {$exception->getMessage()}");
        }
    }

    // Keep the inserted or refreshed unbound row locked until all registration writes finish.
    private static function register(string $actorName, array $data, \Synth\Core\DbManager\Characters\NpcMaster $npcMaster): int
    {
        $profileFields = self::flattenFields($data);
        $refid = trim((string)($profileFields['refid'] ?? ''));
        $insertedId = \synth_upsert_npc_profile(\Synth\Bootstrap::db(), $actorName, $refid, $profileFields, null, true);

        $metadataUpdates = [
            'actor_profile' => self::sanitizePayload($data),
            'actor_profile_updated' => time(),
        ];
        if (!empty($data['special']) && is_array($data['special'])) {
            $metadataUpdates['special'] = $data['special'];
        }
        if (!empty($data['skills']) && is_array($data['skills'])) {
            $metadataUpdates['skills'] = \buildSkillsMetadataValue($data['skills']);
        }
        if (!empty($data['stats']) && is_array($data['stats'])) {
            $metadataUpdates['stats'] = \buildStatsMetadataValue($data['stats']);
        }
        if (!empty($data['equipment']) && is_array($data['equipment']) && self::hasNonEmptyEquipment($data['equipment'])) {
            $metadataUpdates['equipment'] = \buildEquipmentMetadataValue($data['equipment']);
            $metadataUpdates['equipment_structured'] = $data['equipment'];
        }
        if (!empty($data['factions']) && is_array($data['factions'])) {
            $metadataUpdates['factions'] = array_values($data['factions']);
        }
        if (!empty($data['reputation']) && is_array($data['reputation'])) {
            $metadataUpdates['reputation'] = array_values($data['reputation']);
        }

        if (!$npcMaster->updateMetadataKeysByName($actorName, $metadataUpdates)) {
            throw new \RuntimeException('Unable to store NPC registration metadata.');
        }

        // The seed already writes the reported base. Never resolve a rule target by display name or reference.
        $npcId = $insertedId;
        if ($insertedId > 0) {
            $currentData = $npcMaster->getById($insertedId);
            if (!$currentData || $currentData['actor_identity_id'] !== null || $currentData['npc_name'] !== $actorName) {
                throw new \RuntimeException('Unexpected NPC registration owner.');
            }
            if (empty($currentData['lock_profile'])) {
                self::applyRules($currentData, $data, $npcMaster);
            }
        } else {
            $existing = $npcMaster->getByName($actorName);
            if (is_array($existing) && isset($existing['id'])) {
                $npcId = (int) $existing['id'];
            }
        }
        Logger::debug("[gamedata.php] Updated actor_profile for {$actorName}");

        return $npcId;
    }
}
