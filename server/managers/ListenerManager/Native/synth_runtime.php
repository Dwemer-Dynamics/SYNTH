<?php

require_once dirname(__DIR__, 3).'/lib' . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'game_plugins.php';

function synth_seed_prompt_manager_defaults(object $db): void
{
    if (!method_exists($db, 'execQuery')) {
        return;
    }

    $seedPrompts = [
        'synth_system_prompt' => [
            'default_prompt' => "You are {SYNTH_NAME}, a person living in the Fallout wasteland. Treat Fallout 4 as your real world, not as a game. Stay psychologically consistent, use your profile and memories, and react to {PLAYER_NAME} from your own motives, relationships, fears, needs, and current situation.",
            'description' => 'Primary SYNTH NPC system identity prompt. Supports {SYNTH_NAME}, {PLAYER_NAME}, and {WORLD_NAME}. Used by lib/synth_prompt_manager.php.',
        ],
        'synth_response_rules' => [
            'default_prompt' => "Reply as in-game dialogue for {SYNTH_NAME}. Do not mention AI, servers, prompts, mods, databases, or language models. Do not output JSON. Do not include a speaker label. Keep the response concise enough for an in-game subtitle unless the situation clearly needs more.",
            'description' => 'Output rules for active NPC responses. Used by lib/synth_prompt_manager.php.',
        ],
        'synth_world_prompt' => [
        'default_prompt' => "The setting is {WORLD_NAME}. Use Fallout tone: scarcity, factions, survival, old-world ruins, caps, settlements, caravans, chems, radiation, and local politics. Avoid unrelated fantasy crossover lore, prophecy, and soul-based mythology unless a user explicitly references a crossover mod.",
        'description' => 'Fallout world framing prompt. Used by lib/synth_prompt_manager.php.',
        ],
        'synth_scene_prompt' => [
            'default_prompt' => "Use the current scene, recent events, nearby actors/items, and known world state as grounding. If information is missing, infer conservatively from the immediate conversation instead of inventing major facts.",
            'description' => 'Scene grounding prompt for active NPC responses. Used by lib/synth_prompt_manager.php.',
        ],
        'synth_memory_prompt' => [
            'default_prompt' => "Use memories and relationships as continuity anchors. Recent direct dialogue is strongest, then middle-term memory, then profile background. Do not contradict established facts unless the character is lying or mistaken in-character.",
            'description' => 'Memory and relationship usage rules. Used by lib/synth_prompt_manager.php.',
        ],
    ];

    foreach ($seedPrompts as $key => $row) {
        \Synth\Core\DbManager\Dao\PromptDao::current($db)->upsertDefault((string)$key, (string)$row['default_prompt'], (string)$row['description']);
    }
}

function synth_ensure_profile_defaults(object $db): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $defaultNpcId = \Synth\Core\DbManager\Dao\ProfileDao::current($db)->repairDefaults();
    if ($defaultNpcId === null) {
        return;
    }

    \Synth\Core\DbManager\Dao\NpcDao::current($db)->assignProfileWhereMissing($defaultNpcId);
}

function synth_parse_payload_fields(string $payload): array
{
    $fields = [];
    $trimmed = trim($payload);
    if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
        $decoded = json_decode($trimmed, true);
        if (is_array($decoded)) {
            foreach ($decoded as $key => $value) {
                if (is_scalar($value) || $value === null) {
                    $fields[$key] = $value;
                }
            }

            foreach ([
                'target' => ['name' => ['target', 'npc'], 'refid' => ['target_refid', 'npc_id']],
                'speaker' => ['name' => ['speaker', 'actor_name'], 'refid' => ['speaker_refid', 'actor_refid']],
                'player_actor' => ['name' => ['player']],
                'player' => ['name' => ['player']],
            ] as $objectKey => $mapping) {
                if (!isset($decoded[$objectKey]) || !is_array($decoded[$objectKey])) {
                    continue;
                }

                foreach ($mapping as $sourceKey => $aliases) {
                    if (!isset($decoded[$objectKey][$sourceKey]) || !is_scalar($decoded[$objectKey][$sourceKey])) {
                        continue;
                    }

                    foreach ($aliases as $alias) {
                        if (!isset($fields[$alias]) || trim(strval($fields[$alias])) === '') {
                            $fields[$alias] = $decoded[$objectKey][$sourceKey];
                        }
                    }
                }
            }

            if (isset($decoded['audience_snapshot']) && is_array($decoded['audience_snapshot'])) {
                $encodedAudience = json_encode($decoded['audience_snapshot'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                if (is_string($encodedAudience)) {
                    $fields['audience_snapshot'] = $encodedAudience;
                }
            }

            return $fields;
        }
    }

    return [];
}

function synth_first_payload_value(array $fields, array $keys): string
{
    foreach ($keys as $key) {
        if (isset($fields[$key]) && trim(strval($fields[$key])) !== '') {
            return trim(strval($fields[$key]));
        }
    }

    return '';
}

function synth_extract_npc_refid(string $payload, array $fields = []): string
{
    if (empty($fields)) {
        $fields = synth_parse_payload_fields($payload);
    }

    return synth_first_payload_value($fields, [
        'npc_id',
        'npc_refid',
        'refid',
        'ref_id',
        'reference_id',
        'actor_refid',
        'target_refid',
    ]);
}

function synth_extract_player_text(string $payload): string
{
    $fields = synth_parse_payload_fields($payload);
    $text = synth_first_payload_value($fields, [
        'text',
        'message',
        'input',
        'utterance',
        'player_text',
        'speech',
    ]);
    if ($text !== '') {
        return $text;
    }

    return '';
}

function synth_extract_npc_profile_fields(string $payload): array
{
    $fields = synth_parse_payload_fields($payload);

    $aliases = [
        'refid' => ['npc_id', 'npc_refid', 'refid', 'ref_id', 'reference_id', 'actor_refid', 'target_refid'],
        'baseid' => ['baseid', 'base_id', 'actor_baseid', 'formid', 'form_id'],
        'reference_origin_plugin' => ['reference_origin_plugin', 'ref_plugin', 'origin_plugin'],
        'base_origin_plugin' => ['base_origin_plugin', 'base_plugin'],
        'gender' => ['gender', 'sex'],
        'race' => ['race', 'species'],
        'strength' => ['strength'],
        'perception' => ['perception'],
        'endurance' => ['endurance'],
        'charisma' => ['charisma'],
        'intelligence' => ['intelligence'],
        'agility' => ['agility'],
        'luck' => ['luck'],
        'barter' => ['barter'],
        'energy_weapons' => ['energy_weapons', 'energyweapons'],
        'explosives' => ['explosives'],
        'guns' => ['guns'],
        'lockpick' => ['lockpick'],
        'medicine' => ['medicine'],
        'melee_weapons' => ['melee_weapons', 'meleeweapons'],
        'repair' => ['repair'],
        'science' => ['science'],
        'sneak' => ['sneak'],
        'speech' => ['speech'],
        'survival' => ['survival'],
        'unarmed' => ['unarmed'],
        'head' => ['head'],
        'upper_body' => ['upper_body', 'upperbody'],
        'left_hand' => ['left_hand', 'lefthand'],
        'right_hand' => ['right_hand', 'righthand'],
        'hair' => ['hair'],
        'weapon' => ['weapon'],
        'upper_body_addon' => ['upper_body_addon', 'upperbodyaddon'],
        'lower_body_addon' => ['lower_body_addon', 'lowerbodyaddon'],
        'level' => ['level'],
        'health' => ['health'],
        'health_max' => ['health_max', 'healthmax', 'max_health'],
        'action_points' => ['action_points', 'actionpoints', 'ap'],
        'action_points_max' => ['action_points_max', 'actionpointsmax', 'ap_max', 'max_ap'],
        'scale' => ['scale'],
        'xp' => ['xp', 'experience'],
        'karma' => ['karma'],
        'class' => ['class', 'npc_class', 'actor_class'],
        'faction' => ['faction', 'factions'],
        'reputation' => ['reputation'],
        'location' => ['location', 'cell', 'worldspace'],
        'voice' => ['voice', 'voiceid', 'voice_id'],
        'voice_formid' => ['voice_formid', 'voice_form_id'],
        'voice_name' => ['voice_name', 'voicename'],
        'confidence' => ['confidence'],
        'aggression' => ['aggression'],
        'assistance' => ['assistance'],
        'morality' => ['morality'],
    ];

    $data = [];
    foreach ($aliases as $target => $keys) {
        $value = synth_first_payload_value($fields, $keys);
        if ($value !== '') {
            $data[$target] = $value;
        }
    }

    return $data;
}

function synth_parse_actor_pair_list(string $value): array
{
    $items = [];
    foreach (preg_split('/[#|,]/', $value) as $entry) {
        $entry = trim(strval($entry));
        if ($entry === '') {
            continue;
        }

        [$formid, $rank] = array_pad(explode(':', $entry, 2), 2, '');
        $formid = trim($formid);
        if ($formid === '') {
            continue;
        }

        $items[] = [
            'formid' => $formid,
            'rank' => trim($rank) !== '' ? intval($rank) : 0,
        ];
    }

    return $items;
}

function synth_default_npc_profile_id(object $db, bool $allowLegacyFallback = true): ?int
{
    $profiles = \Synth\Core\DbManager\Dao\ProfileDao::current($db);
    $id = $profiles->defaultNpcId() ?? ($allowLegacyFallback ? $profiles->firstId() : null);

    return $id !== null && $id > 0 ? $id : null;
}

function synth_npc_name_to_codename(string $npcName): string
{
    $codename = strtolower(trim($npcName));
    $codename = strtr($codename, [" " => "_", "'" => "+"]);
    $codename = preg_replace('/[^\w+-]/u', '', $codename);
    return is_string($codename) ? $codename : '';
}

function synth_normalize_formid(string $formid): string
{
    $formid = strtolower(trim($formid));
    $formid = preg_replace('/^0x/i', '', $formid);
    $formid = preg_replace('/[^0-9a-fx]+/i', '', $formid);
    return is_string($formid) ? $formid : '';
}

// Resolve a runtime or stable form reference into the plugin/local-ID identity used by template mappings.
function synth_resolve_actor_form_identity(object $db, string $formid, string $originPlugin = ''): ?array
{
    $formid = trim($formid);
    $originPlugin = trim($originPlugin);
    if ($formid === '') {
        return null;
    }

    $stable = synthParseStableFormReference($formid);
    if (is_array($stable)) {
        return [
            'plugin' => strval($stable['plugin_name']),
            'local_formid' => strtoupper(strval($stable['local_formid'])),
        ];
    }

    $runtime = synthNormalizeRuntimeFormId($formid);
    if ($runtime === '') {
        return null;
    }
    if ($originPlugin === '') {
        $plugin = synthGetLoadedGamePluginByRuntimeFormId($runtime);
        $originPlugin = strval($plugin['plugin_name'] ?? '');
    }
    if ($originPlugin === '') {
        return null;
    }

    return [
        'plugin' => $originPlugin,
        'local_formid' => synthExtractLocalFormIdFromRuntimeFormId($runtime),
    ];
}

function synth_fetch_bio_template(
    object $db,
    string $npcName,
    string $refid = '',
    string $baseid = '',
    string $referencePlugin = '',
    string $basePlugin = ''
): ?array
{
    if (!method_exists($db, 'fetchOne')) {
        return null;
    }

    $fetchMappedTemplate = static function (array $identity, bool $reference) use ($db): ?array {
        $plugin = strval($identity['plugin'] ?? '');
        $localFormid = strtoupper(strval($identity['local_formid'] ?? ''));
        if ($plugin === '' || $localFormid === '') {
            return null;
        }
        $row = \Synth\Core\DbManager\Dao\NpcBiographyTemplateDao::current($db)->mappedTemplate($plugin, $localFormid, $reference);
        return (is_array($row) && !empty($row['npc_name'])) ? $row : null;
    };

    $referenceIdentity = synth_resolve_actor_form_identity($db, $refid, $referencePlugin);
    if (is_array($referenceIdentity)) {
        $row = $fetchMappedTemplate($referenceIdentity, true);
        if (is_array($row)) {
            return $row;
        }
    }

    $baseIdentity = synth_resolve_actor_form_identity($db, $baseid, $basePlugin);
    if (is_array($baseIdentity)) {
        $row = $fetchMappedTemplate($baseIdentity, false);
        if (is_array($row)) {
            return $row;
        }
    }

    $normalizedRefid = synth_normalize_formid($refid);
    if ($normalizedRefid !== '') {
        $row = \Synth\Core\DbManager\Dao\NpcBiographyTemplateDao::current($db)->unmappedByRefid($normalizedRefid);
        if (is_array($row) && !empty($row['npc_name'])) {
            return $row;
        }
    }

    $codename = synth_npc_name_to_codename($npcName);
    if ($codename === '') {
        return null;
    }

    $row = \Synth\Core\DbManager\Dao\NpcBiographyTemplateDao::current($db)->unmappedByCodenameOrName($codename, $npcName);
    if (is_array($row) && !empty($row['npc_name'])) {
        return $row;
    }

    $row = \Synth\Core\DbManager\Dao\NpcBiographyTemplateDao::current($db)->unmappedByCodenamePrefix($codename);

    return (is_array($row) && !empty($row['npc_name'])) ? $row : null;
}

function synth_is_temporary_silent_voice(string $voiceId, string $voiceName = ''): bool
{
    $voiceKey = strtolower(preg_replace('/[^a-z0-9]+/i', '', $voiceId . ' ' . $voiceName));
    if ($voiceKey === '') {
        return false;
    }

    return str_contains($voiceKey, 'nodialogue') ||
        str_contains($voiceKey, 'donotrecord') ||
        str_contains($voiceKey, 'nvdlec01femaleunquenodialogue') ||
        str_contains($voiceKey, 'nvdlc01femaleunquenodialogue');
}

function synth_ensure_npc(object $db, string $npcName, string $refid = '', array $profileFields = []): void
{
    require_once dirname(__DIR__, 3).'/managers/CharacterManager/Native/synth_npc_identity.php';
    if (synth_npc_native_request()) {
        $db->withNativeRequestLock(static function() use($db,$npcName,$refid,$profileFields):void {
            $actorId=synth_npc_request_actor_id($db,$npcName);
            if ($actorId===null) throw new RuntimeException('Native NPC profile has no captured actor owner.');
            $identity=\Synth\Core\DbManager\Dao\ActorIdentityDao::current($db)->identityRow(intval($actorId));
            $context=synth_protocol_current_context($db,\Synth\Bootstrap::requestEvent()['json']);
            if (!$identity || !$context) throw new RuntimeException('Native NPC profile snapshot is unavailable.');
            // Dialogue text and stale caller globals are not sources of physical/voice profile metadata.
            $captured=['reference_origin_plugin'=>$identity['origin_plugin']];
            $capturedState=null;
            foreach ($context['payload']['actor_states'] ?? [] as $state) {
                $owner=$state['actor'] ?? [];
                if (strcasecmp($owner['form_id'] ?? '',$identity['full_form_id'])!==0
                    || strcasecmp($owner['origin_plugin'] ?? '',$identity['origin_plugin'])!==0
                    || ($owner['playthrough_id'] ?? '')!==$identity['playthrough_id']) continue;
                $capturedState=$state;
                $captured+=['baseid'=>$state['base_form_id'] ?? '','base_origin_plugin'=>$state['base_origin_plugin'] ?? '',
                    'gender'=>$state['sex'] ?? '','race'=>$state['race'] ?? ''];
                $voice=trim((string)($state['voice_type'] ?? ''));
                if (preg_match('/^[A-Za-z0-9_+-]{1,128}$/D',$voice)) {
                    $captured['voice']=strtolower($voice);$captured['voice_name']=$voice;
                }
                break;
            }
            // A frozen dialogue capture may predate another load. Only link the current actor evidence.
            $reading = $capturedState === null ? null
                : \Synth\Core\DbManager\Dao\ActorIdentityDao::current($db)->lockedFactionMetadata((int) $actorId);
            // Use the locked base for template lookup and restore its stable ID after the profile seed.
            $baseIdentity = synthBuildStableFormReference(
                $reading['base_origin_plugin'] ?? '',
                synthExtractLocalFormIdFromRuntimeFormId($reading['base_form_id'] ?? '')
            );
            if ($baseIdentity !== '') {
                $captured['baseid'] = $reading['base_form_id'];
                $captured['base_origin_plugin'] = $reading['base_origin_plugin'];
            }
            synth_upsert_npc_profile($db,$npcName,$identity['full_form_id'],$captured,$actorId);
            if ($reading !== null && !\Synth\Core\DbManager\Dao\NpcDao::current($db)->mergeFactionData(
                (int) $actorId, $reading['factions'], $reading['observation'], $reading['completeness'], $baseIdentity
            )) {
                throw new RuntimeException('Unable to link actor faction metadata.');
            }
        },2000);
        return;
    }
    synth_upsert_npc_profile($db,$npcName,$refid,$profileFields,null);
}

// Native callers hold the request lock and provide a resolved actor; legacy rows stay unbound.
function synth_upsert_npc_profile(object $db, string $npcName, string $refid, array $profileFields, ?int $actorId, bool $legacyRegistration = false): int
{
    $npcName = trim($npcName);
    if ($npcName === '' || $npcName === 'The Narrator') {
        return 0;
    }

    if ($actorId === null) {
        $refid = \Synth\Managers\NpcRegistration\ActorProfileRegistration::resolveReference([
            $refid, $profileFields['refid'] ?? null, $profileFields['identity']['refid'] ?? null,
        ]);
    } elseif ($refid === '' && !empty($profileFields['refid'])) {
        $refid = strval($profileFields['refid']);
    }

    $gender = trim(strval($profileFields['gender'] ?? ''));
    $race = trim(strval($profileFields['race'] ?? ''));
    $voice = trim(strval($profileFields['voice'] ?? ''));
    $voiceFormId = trim(strval($profileFields['voice_formid'] ?? ''));
    $voiceName = trim(strval($profileFields['voice_name'] ?? ''));
    $actorProfileVoice = $voice;
    if (synth_is_temporary_silent_voice($voice, $voiceName)) {
        $voice = '';
        $voiceFormId = '';
        $voiceName = '';
    }
    $initialProfileId = synth_default_npc_profile_id($db, $actorId === null);
    $baseid = trim(strval($profileFields['baseid'] ?? ''));
    $referencePlugin = trim(strval($profileFields['reference_origin_plugin'] ?? ''));
    $basePlugin = trim(strval($profileFields['base_origin_plugin'] ?? ''));
    $bioTemplate = synth_fetch_bio_template(
        $db,
        $npcName,
        $refid,
        $baseid,
        $referencePlugin,
        $basePlugin
    );

    $templateValue = static function (string $key) use ($bioTemplate): string {
        return is_array($bioTemplate) ? trim(strval($bioTemplate[$key] ?? '')) : '';
    };

    $core = $templateValue('core');
    $npcStaticBio = $templateValue('npc_static_bio');
    $worldknowledgeTags = $templateValue('worldknowledge_tags');
    $personality = $templateValue('personality');
    $relationships = $templateValue('relationships');
    $occupation = $templateValue('occupation');
    $appearance = $templateValue('appearance');
    // Authored expertise joins the background once; the skills column never carries authored or runtime stats.
    require_once dirname(__DIR__, 3).'/managers/CharacterManager/Native/synth_biography.php';
    $npcStaticBio = synth_biography_background($npcStaticBio, $templateValue('skills'));
    $skills = '';
    $speechstyle = $templateValue('speechstyle');
    $goals = $templateValue('goals');

    if ($personality === '') {
        $personality = 'A Fallout 4 wasteland resident. Replace this generated SYNTH seed profile with richer character data when available.';
    }
    if ($speechstyle === '') {
        $speechstyle = 'Speaks plainly and reacts to the Sole Survivor and the current situation.';
    }

    if ($gender === '') {
        $gender = $templateValue('gender');
    }
    if ($race === '') {
        $race = $templateValue('race');
    }
    $isMappedCreature = is_array($bioTemplate)
        && in_array($bioTemplate['is_nonverbal_creature'] ?? false, [true, 1, '1', 't', 'true'], true);
    if ($isMappedCreature) {
        $voice = $templateValue('voiceid');
        $voiceFormId = '';
        $voiceName = '';
    } elseif ($voice === '') {
        $voice = $templateValue('voiceid');
    }

    $extended = [];
    foreach ($profileFields as $key => $value) {
        if ($value !== '' && !in_array($key, ['refid', 'gender', 'race', 'voice', 'voice_formid', 'voice_name'], true)) {
            if (is_array($value)) {
                $extended[$key] = $value;
            } elseif ($key === 'factions' || $key === 'faction') {
                $parsedFactions = synth_parse_actor_pair_list(strval($value));
                $extended['factions'] = !empty($parsedFactions) ? $parsedFactions : $value;
            } else {
                $extended[$key] = $value;
            }
        }
    }
    if ($voice !== '' || $voiceFormId !== '' || $voiceName !== '') {
        $extended['voice_metadata'] = [
            'voiceid' => $voice,
            'voice_formid' => $voiceFormId,
            'voice_name' => $voiceName,
            'source' => $isMappedCreature ? 'creature_bio_template' : 'actor_profile',
            'updated_at' => time(),
        ];
    }

    $metadataPayload = [
        'source' => 'synth',
        'game' => 'fo4',
        'last_seen_by' => 'main.php',
    ];
    if (is_array($bioTemplate) && !empty($bioTemplate['npc_name'])) {
        $metadataPayload['bio_template'] = $bioTemplate['npc_name'];
    }

    $metadata = json_encode($metadataPayload, JSON_UNESCAPED_SLASHES);
    $extendedJson = json_encode($extended, JSON_UNESCAPED_SLASHES);

    $profileToken=$actorId===null ? md5($npcName) : md5('synth:npc:actor:'.$actorId);
    try {
        return \Synth\Core\DbManager\Dao\NpcDao::current($db)->seedProfile($actorId, $npcName, ['core'=>$core,'npc_static_bio'=>$npcStaticBio,
            'worldknowledge_tags'=>$worldknowledgeTags,'personality'=>$personality,'relationships'=>$relationships,'occupation'=>$occupation,
            'appearance'=>$appearance,'skills'=>$skills,'speechstyle'=>$speechstyle,'goals'=>$goals,'gender'=>$gender,'race'=>$race,
            'voice'=>$voice,'baseid'=>$baseid], $refid, $initialProfileId, $metadata, $extendedJson,
            $profileToken, $isMappedCreature, $actorProfileVoice, $legacyRegistration);
    } catch (Throwable $failure) {
        throw new RuntimeException('Unable to persist NPC profile.', 0, $failure);
    }
}

?>
