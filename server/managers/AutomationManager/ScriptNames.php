<?php

/**
 * Turns the names a script uses into the NPCs and places of one playthrough. A name that fits nobody, or several, is
 * refused with the names it could mean, so a script never moves the wrong NPC.
 *
 * Roles are filled when the script starts, by whoever fits then ($roles, AutomationGame). Without $roles (a script that is
 * only checked or saved) a role is a stand-in with the id -1.
 */
declare(strict_types=1);

namespace Synth\Managers\AutomationManager;

use Closure;
use InvalidArgumentException;
use Synth\Core\Entities\System\AutomationFeed;

final class ScriptNames
{
    public const ROLES = [
        'follower' => 'the nearest companion or follower with the player',
        'nearest' => 'the nearest person who is not hostile',
    ];
    private const LISTED = 8;

    /**
     * @param list<string>|null $plugins the loaded plugins; null when no load order is known yet
     * @param Closure(string): array{npc: int, name: string}|null $roles
     */
    public function __construct(private readonly string $playthrough, private readonly ?array $plugins, private readonly ?Closure $roles = null)
    {
    }

    /** @return array{npc: int, name: string} */
    public function npc(int|string $name): array
    {
        $name = is_string($name) ? trim($name) : $name;
        if (is_int($name) || ctype_digit($name)) {
            $row = AutomationFeed::npc($this->playthrough, (int) $name);
            if ($row === null) {
                throw new InvalidArgumentException("No NPC with the id {$name} is known in this playthrough.");
            }

            return ['npc' => $row['id'], 'name' => $row['name']];
        }
        $row = self::one(AutomationFeed::npcsNamed($this->playthrough, $name, self::LISTED), $name, 'NPC');

        return ['npc' => $row['id'], 'name' => $row['name']];
    }

    /** @return array{npc: int, name: string} */
    public function role(string $role): array
    {
        return $this->roles === null ? ['npc' => -1, 'name' => $role] : ($this->roles)($role);
    }

    /** A place an NPC can be sent to when the player has discovered it; any other place is found by name and checked again at travel time. @return array{location_id: int, name: string} */
    public function place(string $name): array
    {
        $rows = $this->plugins === null ? [] : AutomationFeed::placesNamed($this->playthrough, $name, $this->plugins, self::LISTED);
        $row = self::one($rows === [] ? AutomationFeed::catalogPlaces($name, self::LISTED) : $rows, $name, 'place');

        return ['location_id' => $row['location_id'], 'name' => $row['name']];
    }

    /** The one row a name means: the only exact match, else the only match. @param list<array<string, mixed>> $rows @return array<string, mixed> */
    private static function one(array $rows, string $name, string $what): array
    {
        $exact = array_values(array_filter($rows, static fn (array $row): bool => mb_strtolower($row['name']) === mb_strtolower(trim($name))));
        $found = $exact === [] ? $rows : $exact;
        if (count($found) === 1) {
            return $found[0];
        }
        if ($found === []) {
            throw new InvalidArgumentException("No {$what} named \"{$name}\" is known in this playthrough.");
        }
        throw new InvalidArgumentException("More than one {$what} fits \"{$name}\": ".implode(', ', array_map(
            static fn (array $row): string => $row['name'].(isset($row['id']) ? " (id {$row['id']})" : ''),
            $found
        )).'.'.(isset($found[0]['id']) ? ' Use the id.' : ' Use the full name.'));
    }
}
