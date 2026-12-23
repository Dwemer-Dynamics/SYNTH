<?php

// Global Settings compares only plain biography fields, without assembling a dialogue request.
declare(strict_types=1);

namespace Synth\Managers\PromptManager;

use Synth\Core\Entities\System\AiQuest;
use Synth\Core\Entities\System\Npc;

final class PromptPreview
{
    /** The NPCs the preview can show: those who spoke in the loaded game, newest first. */
    public static function speakers(): array
    {
        $session = AiQuest::loadedSession();

        return $session === null ? [] : Npc::previewSpeakers($session);
    }

    /** Reject a concurrent load, new line or edit. Neither session identifiers nor log content leave this read. */
    public static function read(?int $npc = null): ?array
    {
        $session = AiQuest::loadedSession();
        if ($session === null || ($row = Npc::previewSpeaker($session, $npc)) === null) {
            return null;
        }

        $sections = [];
        foreach (['personality', 'occupation', 'goals', 'appearance'] as $tag) {
            $text = trim((string) $row[$tag]);
            if ($text !== '' && !strpbrk($text, '<>')) {
                $sections[$tag] = $text;
            }
        }
        if (!$sections || $row !== Npc::previewSpeaker($session, $npc) || $session !== AiQuest::loadedSession()) {
            return null;
        }

        return [
            'npc' => (int) $row['id'],
            'name' => $row['name'],
            'sections' => $sections,
            'saved' => \synthNormalizePromptContextOptions($row['selection']),
            // Whole input reported for the delivered call. Never scale biography sections from it.
            'recorded' => $row['recorded'] === null ? null : (int) $row['recorded'],
            'at' => $row['receipt_at'],
        ];
    }
}
