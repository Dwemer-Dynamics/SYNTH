<?php

namespace Synth\Managers\CharacterManager;

use Synth\Core\CharacterKey;
use Synth\Core\DbManager\Dao\CharacterDao;
use Synth\Core\Entities\System\Profile;
use Synth\Core\LlmDriver;
use Synth\Core\PlacedCharacter;
use Synth\Core\TurnRejected;
use Synth\Core\TurnRequest;
use Synth\Managers\DialogueManager\BackupChat;

require_once dirname(__DIR__, 2).'/core/contracts/dialogue.php';
require_once dirname(__DIR__, 2).'/core/entities/dialogue.php';
require_once dirname(__DIR__, 2).'/core/dbmanager/dao/CharacterDao.php';

// Resolves the addressed target to a registered placed NPC: stable placed key, current runtime binding,
// the profile that owns its model, backup models and voice, and its save-visible dynamic profile.
final class CharacterManager
{
    public function __construct(private CharacterDao $characters, private object $db, private LlmDriver $llm) {}

    public function resolve(TurnRequest $request): PlacedCharacter
    {
        $target = is_array($request->context['target'] ?? null) ? $request->context['target'] : null;
        if ($target === null || trim(strval($target['display_name'] ?? '')) === '') throw new TurnRejected('target_missing');
        // identity.runtime_actors: a typed runtime-actor target is refused with the resolver's reason (unregistered, stale,
        // invalid identity). A resolved one is still not a placed reference: runtime actors are not admitted to turns yet.
        if (($target['reference_kind'] ?? null) === 'runtime_actor'
            && \Synth\Managers\NpcRegistration\RuntimeActorWire::isSupported($request->event)) {
            throw new TurnRejected($this->characters->runtimeTargetReason(strval($target['playthrough_id'] ?? ''), $target)
                ?? 'target_not_placed_reference');
        }
        $key = CharacterKey::of($target);
        if ($key === null) throw new TurnRejected('target_not_placed_reference');
        $row = $this->characters->registered(CharacterKey::runtimeFormId($target['form_id']),
            $target['origin_plugin'], $target['playthrough_id']);
        if ($row === null) throw new TurnRejected('npc_not_registered');
        // Storage is keyed by the runtime binding. Another identity for the same plugin-local reference means
        // the load order moved; continuity cannot be proven, so the turn is not admitted.
        $local = CharacterKey::localReference($target['form_id']);
        foreach ($this->characters->otherFormIds($target['origin_plugin'], $target['playthrough_id'], intval($row['identity_id'])) as $other) {
            if (CharacterKey::localReference($other) === $local) throw new TurnRejected('load_order_identity_ambiguous');
        }
        $npc = $this->characters->npc(intval($row['npc_id']));
        $profile = $this->characters->profile(intval($row['profile_id']));
        if ($npc === null || $profile === null) throw new TurnRejected('npc_not_registered');
        // The admitted save's latest revision for this exact identity replaces only the five dynamic fields of this
        // turn's copy; prompt head, biography, voice and connector stay base. A failed read is a backend failure.
        $saved = $this->characters->savedProfile($request->event, intval($row['identity_id']));
        if ($saved !== null) $npc = array_replace($npc, \synth_profile_fields($saved['fields']));
        // Legacy /talk keeps the registered primary. Only negotiated input can name a chat mode.
        $activeConnector = $row;
        $choice = ChatModes::exchange($request->event, $this->db, $this->llm, $profile);
        if ($choice !== null) {
            $id = ChatModes::connector($profile, $choice, $this->db, $this->llm);
            // ChatModes already applied Standard inheritance. Even a matching primary may have disappeared.
            $activeConnector = $id === null ? null : $this->characters->connector($id);
            if ($activeConnector === null) throw new TurnRejected('llm_connector_unavailable');
        }
        // The profile's opted-in backup connectors, then the global Backup Chat Model; one removed since it was chosen is simply skipped.
        $fallbacks = [];
        $fallbackProfile = $profile;
        if ($choice !== null) $fallbackProfile['llm_primary_id'] = $activeConnector['id'];
        $backups = BackupChat::ids(Profile::dialogueFallbackConnectorIds($fallbackProfile),
            $fallbackProfile['metadata'] ?? null, intval($activeConnector['id'] ?? 0));
        foreach ($backups as $connectorId) {
            $connector = $this->characters->connector($connectorId);
            if ($connector !== null) $fallbacks[] = $connector;
        }
        return new PlacedCharacter($key, $target, intval($row['identity_id']), $npc, $profile, $activeConnector, $fallbacks);
    }
}
