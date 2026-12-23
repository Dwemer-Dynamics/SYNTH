<?php

require_once __DIR__.'/synth_rechat_prepare.php';
// Loads NpcMaster with the NPC identity, voice clone and game plugin helpers its file requires.
class_exists(\Synth\Core\DbManager\Characters\NpcMaster::class);
// Loads Narrator with the protocol state helpers its file requires.
class_exists(\Synth\Core\DbManager\Settings\Narrator::class);
require_once dirname(__DIR__, 3).'/drivers/llm/Native/llm_randomizer.php';

// Load only the prepared role's live profile. Voice synthesis/resolution remains in the speech stage, outside this lock.
function synth_rechat_load_profile($db, array $event): array
{
    $load=static function($connection,array $owner) use($db,$event) {
        if ($owner!==$event) throw new LogicException('rechat_profile_owner_changed');
        if (!\Synth\Core\DbManager\Dao\SavepointDao::open($connection,'synth_rechat_profile')) throw new RuntimeException('rechat_profile_savepoint_failed');
        try {
            $selection=synth_rechat_prepared_selection($db,$event);
            if ($selection['role']==='terminal') throw new LogicException('rechat_profile_terminal');
            $npcMaster=new \Synth\Core\DbManager\Characters\NpcMaster();
            $narrator=null;
            if ($selection['role']==='npc') {
                $character=$npcMaster->getById($selection['npc_id']);
                $stateWriter=$npcMaster;
            } else {
                $narrator=new \Synth\Core\DbManager\Settings\Narrator();
                $character=$narrator->getNarratorData();
                $character['metadata']=$narrator->get('rechat_randomizer_state') ?? '{}';
                // The narrator's conceptual ID is not a core_npc_master primary key.
                $stateWriter=new class($narrator) {
                    public function __construct(private \Synth\Core\DbManager\Settings\Narrator $narrator) {}
                    public function updateByArray(array $data): bool
                    {
                        if (!$this->narrator->set('rechat_randomizer_state',$data['metadata'])) {
                            throw new RuntimeException('rechat_narrator_randomizer_write_failed');
                        }
                        return true;
                    }
                };
            }
            if (!$character || intval($character['profile_id'] ?? 0)!==intval($selection['profile_id'])
                || ($selection['role']==='npc' && intval($character['actor_identity_id'] ?? 0)!==intval($selection['actor_identity_id']))) {
                throw new LogicException('rechat_selected_binding_changed');
            }
            $profileManager=new \Synth\Core\DbManager\Characters\CoreProfile();
            $profile=$profileManager->getById($selection['profile_id']);
            if (!$profile) throw new LogicException('rechat_selected_binding_changed');
            $choice = $selection['role'] === 'npc' ? ($selection['policy']['chat_mode'] ?? null) : null;
            $connectorId = $choice === null
                ? LLMRandomizer::getConnectorIdForSlot($profile, LLMRandomizer::getConnectorSlot($profile,$character,$stateWriter))
                : \Synth\Managers\CharacterManager\ChatModes::legacyConnector($profile, $choice);
            $connectorManager=new \Synth\Core\DbManager\Connectors\LLMConnector();
            $connector=$connectorManager->getById($connectorId);
            if (!$connector) throw new LogicException('rechat_profile_connector_unavailable');
            $token=strval($character['md5'] ?? '');
            if ($token==='') throw new LogicException('rechat_profile_token_unavailable');

            $inputKeys=['STTFUNCTION','TTSFUNCTION_PLAYER','TTSFUNCTION_PLAYER_VOICE','TTSFUNCTION_PLAYER_VOICE_ID',
                'TTSFUNCTION_PLAYER_LANGUAGE'];
            $inputSettings=array_intersect_key(\Synth\Bootstrap::snapshot(),array_fill_keys($inputKeys,true));
            $connectorManager->setOldGlobals($connector);
            $profileManager->setOldGlobals($profile);
            if ($narrator!==null) {
                $narrator->loadIntoGlobals();
                $narrator->loadCharacterIntoGlobals();
            } else {
                // Preserve the immutable captured label for prompt/wire routing without renaming the managed row.
                $promptCharacter=$character;
                $promptCharacter['npc_name']=$selection['identity']['display_name'];
                $npcMaster->setOldGlobalsFromCurrentNpcData($promptCharacter,false);
            }
            \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_NPC_DATA', $character);
            \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_PROFILE_DATA', $profile);
            \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_CONNECTOR_DATA', $connector);
            \Synth\Bootstrap::set('active_profile', $token);
            \Synth\Bootstrap::set('SYNTH_NAME', $selection['role']==='npc' ? $selection['identity']['display_name'] : 'The Narrator');
            foreach ($inputKeys as $key) {
                if (array_key_exists($key,$inputSettings)) \Synth\Bootstrap::set($key, $inputSettings[$key]); else \Synth\Bootstrap::forget($key);
            }
            // Profile/NPC overrides cannot restore actions which the admitted chain disabled.
            \Synth\Bootstrap::set('RECHAT_ALLOW_ACTIONS', $selection['policy']['allow_actions']);
            \Synth\Bootstrap::set('RECHAT_MODE', $selection['policy']['mode']);
            if (!\Synth\Core\DbManager\Dao\SavepointDao::release($connection,'synth_rechat_profile')) throw new RuntimeException('rechat_profile_release_failed');
            return ['selection'=>$selection,'character'=>$character,'profile'=>$profile,'connector'=>$connector];
        } catch (Throwable $error) {
            if (!\Synth\Core\DbManager\Dao\SavepointDao::rollbackTo($connection,'synth_rechat_profile')
                || !\Synth\Core\DbManager\Dao\SavepointDao::release($connection,'synth_rechat_profile')) throw new RuntimeException('rechat_profile_rollback_failed',0,$error);
            throw $error;
        }
    };
    try {
        return $db->withNativeRequestLock($load,2000);
    } catch (SYNTHNativeRequestLockUnavailable $error) {
        // Appraisal publication can finish between attempts. Revalidate the same prepared selection.
        if (!$db->isTransactionIdle()) throw $error;
        return $db->withNativeRequestLock($load,2000);
    }
}
