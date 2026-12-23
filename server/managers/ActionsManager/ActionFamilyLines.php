<?php

declare(strict_types=1);

namespace Synth\Managers\ActionsManager;

/** Lists the actions of one family on one prompt line (ACTIONS_FAMILY_LINES). */
final class ActionFamilyLines
{
    private const PREFIX = "\nAVAILABLE ACTION: ";

    /**
     * The action rows as prompt text. A family with two or more offered actions becomes one line at its first action's
     * place, with every name, description and argument note kept. Actions without a family keep their own line.
     *
     * @param list<array{0: string, 1: string}> $rows Action code and its prompt line.
     */
    public static function fold(array $rows): string
    {
        $lines = [];
        foreach ($rows as [$code, $line]) {
            $family = ActionRegistry::find($code)?->family;
            $key = $family === null || !str_starts_with($line, self::PREFIX) ? 'row:' . count($lines) : $family;
            $lines[$key][] = $line;
        }
        $text = '';
        foreach ($lines as $members) {
            $text .= count($members) === 1 ? $members[0] : self::PREFIX . 'one of these: '
                . implode('; ', array_map(static fn (string $line): string => substr($line, strlen(self::PREFIX)), $members));
        }

        return $text;
    }
}
