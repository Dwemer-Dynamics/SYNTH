<?php

/**
 * Use PipVision: on a direct player line ("Piper, what do you make of this?") the answering NPC may choose to look
 * through PipVision. The flat game then takes one picture, has it described with the action's id, and the NPC answers
 * about it in a reaction bound to that capture.
 *
 * Offered only while ACTION_USE_PIPVISION is on (default off: each use is one extra vision model call), a PipVision
 * connector is set (the same rule as a describe capture), and the turn is the NPC's own answer to owned flat player
 * text or audio. Rechat, Director, ambient and VR turns never list it. The model names no target and no argument.
 * The 300 in-game second hold per NPC is the declaration's cooldown (ActionDefinitions, ActionCatalog). The capture
 * claims the issued action once, before the provider is called. Ported from CHIM 4 use_soulgaze. See README.md.
 */
declare(strict_types=1);

namespace Synth\Managers\ActionsManager;

final class UsePipVision
{
    public const CODE = 'UsePipVision';
    public const CAPABILITY = 'action.use_pipvision';
    public const SETTING = 'ACTION_USE_PIPVISION';
    /** The visual capture mode the game sends for this action. */
    public const MODE = 'action_describe';

    /** Whether the server switch is on; off when settings are unreadable. */
    public static function enabled(): bool
    {
        try {
            return \Synth\Managers\ConfigManager\ConfigManager::shared()->effective(self::SETTING) === true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Whether a PipVision connector is set and readable, by the rule synthIttDescribe uses. */
    public static function connectorReady(?int $actorId = null, ?object $db = null): bool
    {
        try {
            $metadata = $actorId === null ? \Synth\Core\Entities\System\Profile::targetMetadata()
                : \Synth\Core\Entities\System\Profile::actorMetadata($actorId, $db);
            if (\Synth\Core\Entities\System\Profile::visionOverride($metadata) !== null) {
                return true;
            }
            $id = synthGetGeneralSettingInt('GLOBAL_ITT_CONNECTOR_ID', 0);

            return $id > 0 && (new \Synth\Core\DbManager\Connectors\ITTConnector())->getById($id) !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Whether this request may list or publish the action: owned flat or VR 1.2.72 player text or audio in an ordinary
     * mode, a game that advertised the action and describe captures, the switch on and a connector set.
     *
     * @param array<string, mixed> $event
     */
    public static function offered(array $event): bool
    {
        $lane = ($event['runtime_variant'] ?? '') === 'flat'
            || (($event['runtime_variant'] ?? '') === 'vr' && ($event['runtime_version'] ?? '') === '1.2.72');
        return ($event['protocol_version'] ?? 1) === 2
            && $lane
            && in_array($event['type'] ?? '', ['input_text', 'input_audio'], true)
            && in_array($event['payload']['control']['mode'] ?? 'STANDARD', ['STANDARD', 'WHISPER', 'CLOSE', 'SHOUT'], true)
            && count(array_diff(['dialogue.turn_ownership', 'visual_context.describe', self::CAPABILITY], $event['capabilities'] ?? [])) === 0
            && self::enabled()
            && self::connectorReady();
    }

    /**
     * Accepts an action_describe capture only for an issued, unclaimed Use PipVision action of the capture's subject in
     * this session and load, and claims it. Throws a refusal the endpoint records on the capture; the provider is not
     * called then.
     *
     * @param array<string, mixed> $request a validated v2 visual request
     */
    public static function claimCapture(object $db, array $request, int $actorIdentityId): void
    {
        if (!self::enabled()) {
            throw new \SynthVisualRequestException(409, 'action_disabled', 'Use PipVision is turned off.');
        }
        if (!self::connectorReady($actorIdentityId, $db)) {
            throw new \SynthVisualRequestException(409, 'no_vision_connector', 'No PipVision connector is configured.');
        }
        if ($actorIdentityId < 1 || !\Synth\Core\Entities\System\ActionIntent::claimPipVision(
            $db, strval($request['action_id']), strval($request['session_id']), intval($request['generation']), $actorIdentityId)) {
            throw new \SynthVisualRequestException(409, 'action_not_claimable', 'The capture does not name an issued, unclaimed Use PipVision action of this NPC.');
        }
    }
}
