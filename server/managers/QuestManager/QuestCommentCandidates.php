<?php

/**
 * Which NPCs a quest_updated trigger offers (payload.candidates) may comment on the quest change: those the player
 * already told about a changed quest. EventCommentSpeaker then picks only among them, so a quest comment is never
 * lost to an uninformed pick; with none informed there is no comment, as before.
 *
 * Each offered NPC is tried as this request's speaker (SYNTH_EVENT_COMMENT_SPEAKER) through the existing quest
 * reaction binding, which recomputes the change and reads that NPC's own attributed reports. The trial speaker is
 * always forgotten again; EventCommentSpeaker::pick() still decides who is heard, free and enabled.
 */
declare(strict_types=1);

namespace Synth\Managers\QuestManager;

use Synth\Managers\ContextManager\EventCommentSpeaker;

final class QuestCommentCandidates
{
    /**
     * The actor keys (EventCommentSpeaker::key()) of the offered NPCs informed about a changed quest, in offer order.
     *
     * @param object $db The request's database connection.
     * @param array<string, mixed> $event The admitted quest_updated trigger with payload.candidates.
     * @return list<string>
     */
    public static function informedKeys($db, array $event): array
    {
        require_once __DIR__ . '/Native/quest_reaction.php';
        $informed = [];
        try {
            foreach ($event['payload']['candidates'] ?? [] as $identity) {
                $key = is_array($identity) ? EventCommentSpeaker::key($identity) : null;
                if ($key === null || in_array($key, $informed, true)) {
                    continue;
                }
                \Synth\Bootstrap::set('SYNTH_EVENT_COMMENT_SPEAKER', ['request_id' => $event['request_id'], 'identity' => $identity]);
                $context = synth_protocol_current_context($db, $event);
                if (is_array($context) && synthBindQuestReaction($db, $event, $context) !== null) {
                    $informed[] = $key;
                }
            }
        } finally {
            \Synth\Bootstrap::forget('SYNTH_EVENT_COMMENT_SPEAKER');
        }

        return $informed;
    }
}
