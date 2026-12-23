<?php

namespace Synth\Core\DbManager\Dao;

require_once dirname(__DIR__, 3).'/managers/MessageHandler/Native/synth_protocol_state.php';

// Save-scoped reads over the shared native primitives: the claimed snapshot of the active generation and
// playthrough, and saved-ancestry history in which older and newer saves stay non-destructively visible.
class SaveDao
{
    public function __construct(private $db) {}

    /** Records the save on the session this request already holds: a native event has no shared one to fall back on. */
    public function recordSavePoint(string $playthroughId, string $sessionId, int $generation): bool
    {
        return SavePointRecordDao::current($this->db)->record($playthroughId, $sessionId, $generation);
    }

    public function snapshot(array $event): ?array
    {
        $context = synth_protocol_original_context($this->db, $event);
        if ($context !== null && ($event['type'] ?? '') === 'input_text'
            && ($event['payload']['control']['mode'] ?? '') === 'WHISPER')
            $context = synth_protocol_listener_private_context($context);
        return $context;
    }

    /**
     * Newest first: the player's own input, chat lines in the given delivery states that the named placed
     * NPC already witnessed, and Smart Wait narrator accounts targeted to that NPC. `own` is 1 for that NPC's
     * own replies and 0 for other speakers' attributed lines or Smart Wait accounts.
     * Each row also names its `history_event_id` and `speaker_identity_id` (the in-game history view shows and deletes by them).
     * First-observed vanilla lines (`backgroundchat`) appear only through their canonical witness binding.
     */
    public function conversationRows(array $event, string $targetName, array $deliveredStates, int $limit): array
    {
        $states = implode(',', array_map(fn($state) => $this->db->escapeLiteral(strval($state)), $deliveredStates));
        // Rows of the request's own conversation fill the limit first; the result stays newest first.
        $rank = \Synth\Managers\Conversation\ConversationManager::rankSql($this->db, $event);
        $rows = $this->db->fetchAll(synth_protocol_history_cte($this->db, $event, $targetName)
            ." SELECT type,data,own,history_event_id,speaker_identity_id,topic_kind FROM (SELECT type,data,topic_kind,history_event_id,speaker_identity_id,CASE WHEN type='infoaction' THEN 0 WHEN speaker_identity_id=reader_identity_id THEN 1 ELSE 0 END AS own
            FROM native_history WHERE ((type='inputtext' AND speaker_identity_id=reader_player_id)
                OR (type='chat' AND speaker_identity_id IS NOT NULL AND speaker_identity_id<>reader_player_id
                    AND delivery_state IN ($states))
                OR (type='backgroundchat' AND witness_basis='first_observed' AND speaker_identity_id IS NOT NULL
                    AND speaker_identity_id<>reader_player_id)
                OR (type='infoaction' AND delivery_state='emitted'
                    AND CASE WHEN party IS NOT NULL AND pg_input_is_valid(party, 'jsonb')
                        THEN COALESCE((party::jsonb)->>'source', '') ELSE '' END = 'smart_wait'))
            ORDER BY ".($rank === null ? '' : "($rank) DESC,")."history_event_id DESC LIMIT ".intval($limit).") limited ORDER BY history_event_id DESC");
        return is_array($rows) ? $rows : [];
    }
}
