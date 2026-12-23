<?php

declare(strict_types=1);

namespace Synth\Managers\ListenerManager;

/**
 * Who a reply is spoken to. Pure: no globals, no database.
 *
 * `parse()` splits the model's `listener` field exactly as legacy `parseDialogueListenerNames()` does (separators
 * `,` `&` and the word `and`, empty parts dropped, case-sensitive de-duplication). `pick()` rotates through the
 * group the way the legacy `SCRIPTLINE_LISTENER_CYCLE` counter does, clamped to the last listener.
 */
final class ListenerRouter
{
    /** @return list<string> */
    public static function parse(string $listener): array
    {
        $listener = trim($listener);
        if ($listener === '') {
            return [];
        }
        $parts = preg_split('/\s*(?:,|&|\band\b)\s*/iu', $listener);
        if ($parts === false) {
            return [$listener];
        }
        $names = [];
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part !== '') {
                $names[] = $part;
            }
        }
        return array_values(array_unique($names));
    }

    /**
     * Exact opening address ("Nick, wait here"): indexes of the names the line starts with. A name matches in full, or
     * by its first word of at least three letters, ASCII case-insensitive, followed by , : ! ? or the end of the line.
     * Non-ASCII names never match.
     *
     * @param list<string> $names
     * @return list<int>
     */
    public static function addressed(string $line, array $names): array
    {
        $line = trim($line);
        $matches = [];
        foreach ($names as $index => $name) {
            $name = trim($name);
            if ($name === '' || preg_match('/[^\x00-\x7F]/', $name) === 1) {
                continue;
            }
            $tokens = [$name];
            $first = explode(' ', $name, 2)[0];
            if ($first !== $name && preg_match_all('/[A-Za-z]/', $first) >= 3) {
                $tokens[] = $first;
            }
            foreach ($tokens as $token) {
                if (strncasecmp($line, $token, strlen($token)) === 0
                    && (strlen($line) === strlen($token) || strpbrk($line[strlen($token)], ',:!?') !== false)) {
                    $matches[] = $index;
                    break;
                }
            }
        }
        return $matches;
    }

    /**
     * @param list<string> $group
     * @param int $line zero-based line number within the reply
     */
    public static function pick(array $group, int $line): ?string
    {
        if ($group === []) {
            return null;
        }
        return $group[max(0, min($line, count($group) - 1))];
    }
}
