<?php

// Global Settings compares only plain biography fields, without assembling a dialogue request.
declare(strict_types=1);

namespace Synth\Managers\PromptManager;

use Synth\Core\Entities\System\AiQuest;
use Synth\Core\Entities\System\Npc;

final class PromptPreview
{
    /** Reject a concurrent load, new line or edit. Neither session identifiers nor log content leave this read. */
    public static function read(): ?array
    {
        $session = AiQuest::loadedSession();
        if ($session === null || ($row = Npc::previewSpeaker($session)) === null) {
            return null;
        }

        $sections = [];
        foreach (['personality', 'occupation', 'goals', 'appearance'] as $tag) {
            $text = trim((string) $row[$tag]);
            if ($text !== '' && !strpbrk($text, '<>')) {
                $sections[$tag] = $text;
            }
        }
        if (!$sections || $row !== Npc::previewSpeaker($session) || $session !== AiQuest::loadedSession()) {
            return null;
        }

        return [
            'npc' => (int) $row['id'],
            'name' => $row['name'],
            'sections' => $sections,
            'saved' => \synthNormalizePromptContextOptions($row['selection']),
            'recorded' => $row['measured'] === null ? null : (int) $row['measured'],
            'at' => $row['receipt_at'],
        ];
    }
}
