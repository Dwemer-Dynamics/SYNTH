<?php

// A game location's override as pages and managers read and write it (core_location_override): the shown name, description
// and Hidden flag the player set on the Locations page.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\LocationOverrideDao;
use Synth\Core\Entities\Base\AbstractLocationOverride;

/** One row of core_location_override, and the checked reads and writes of the Locations page. */
final class LocationOverride extends AbstractLocationOverride
{
    use CopiesMappedEntity;

    public const NAME_CHARS = 80;
    public const DESCRIPTION_CHARS = 1000;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractLocationOverride $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** The location with its override (revision 0 when none), or null when the location is not in the catalog. */
    public static function find(?object $db, int $locationId): ?array
    {
        return LocationOverrideDao::current($db)->find($locationId);
    }

    /**
     * Stores a PATCH body {expected_revision, shown_name, description, hidden}: the location as find() returns it, or
     * 'bad_body', 'not_found' or 'stale'. A shown name is 1 to 80 characters without control characters (null or "" for the
     * game's own); a description is at most 1000 characters, keeps line breaks and refuses other control characters (null or ""
     * for none). "Use game values" is {shown_name: null, description: null, hidden: false}.
     *
     * @return array<string, mixed>|string
     */
    public static function save(?object $db, int $locationId, array $body): array|string
    {
        if (array_diff(array_keys($body), ['expected_revision', 'shown_name', 'description', 'hidden']) !== []
            || !is_int($body['expected_revision'] ?? null) || $body['expected_revision'] < 0
            || !array_key_exists('shown_name', $body) || !array_key_exists('description', $body) || !is_bool($body['hidden'] ?? null)) {
            return 'bad_body';
        }
        $name = $body['shown_name'];
        $description = $body['description'];
        if (($name !== null && !is_string($name)) || ($description !== null && !is_string($description))) {
            return 'bad_body';
        }
        $name = $name === null ? '' : trim($name);
        $description = $description === null ? '' : trim(str_replace("\r\n", "\n", $description));
        if (!mb_check_encoding($name, 'UTF-8') || mb_strlen($name) > self::NAME_CHARS || preg_match('/[\p{Cc}]/u', $name) === 1
            || !mb_check_encoding($description, 'UTF-8') || mb_strlen($description) > self::DESCRIPTION_CHARS
            || preg_match('/[^\P{Cc}\n]/u', $description) === 1) {
            return 'bad_body';
        }

        return LocationOverrideDao::current($db)->save($locationId, $body['expected_revision'], $name === '' ? null : $name,
            $description === '' ? null : $description, $body['hidden']);
    }

    /** The overrides of a few catalog locations keyed "<lowercase plugin>|<local id>". @param list<string> $keys */
    public static function forKeys(?object $db, array $keys): array
    {
        return LocationOverrideDao::current($db)->forKeys($keys);
    }
}
