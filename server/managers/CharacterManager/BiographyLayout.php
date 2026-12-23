<?php

declare(strict_types=1);

namespace Synth\Managers\CharacterManager;

final class BiographyLayout
{
    /**
     * Return the profile fields in prompt order and the field after which to insert live appearance context.
     * The renderer visits every field even when its value is empty.
     *
     * @param array<string, string> $fields
     * @return array{array<string, string>, string}
     */
    public static function forRequest(array $fields, string $event, bool $forLetter, bool $forThought): array
    {
        // The profile editor also sets gameRequest to inputtext. Only use the normalized request event.
        if ($forLetter || $forThought || !in_array($event, ['inputtext', 'input_audio', 'activate', 'trigger', 'funcret'], true)) {
            return [$fields, 'SYNTH_APPEARANCE'];
        }

        // Keep all saved fields together before live SPECIAL, equipment, inventory, activity and condition.
        $skills = $fields['SYNTH_SKILLS'];
        unset($fields['SYNTH_SKILLS']);
        $fields['SYNTH_SKILLS'] = $skills;
        return [$fields, 'SYNTH_SKILLS'];
    }
}
