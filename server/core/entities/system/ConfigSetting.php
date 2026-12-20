<?php

// A stored setting as pages and managers see it: the scope, the key, the raw text value and its description. The mapped
// class stays inside the DAO; top-level code only ever holds this one.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\FavoriteSettingsDao;
use Synth\Core\DbManager\Dao\WebSettingsDao;
use Synth\Core\DbManager\Dao\PlayerSettingsDao;
use Synth\Core\Entities\Base\AbstractConfigSetting;


/** One row of core_config_setting, copied out of the loaded entity so changing it never touches the database. */
final class ConfigSetting extends AbstractConfigSetting
{
    use CopiesMappedEntity;

    /** Read a dashboard value and its version together. */
    public static function image(string $key, bool $lock = false, ?object $db = null): ?array {
        return WebSettingsDao::current($db)->image($key, $lock);
    }

    /** Keep comparisons and writes in one bounded transaction. */
    public static function writeSettings(\Closure $work): array {
        return WebSettingsDao::current()->write($work);
    }

    /** Claim only missing targets of an accepted edit. */
    public static function reserve(array $missing): void {
        WebSettingsDao::current()->reserve($missing);
    }


    /** Keep the Player page on the request's legacy session for both reads and managed writes. */
    public static function playerSnapshot(array $editable, array $reported): array {
        return (new PlayerSettingsDao(\Synth\Bootstrap::db()))->snapshot($editable, reported: $reported);
    }

    /** Return the verified Player fields only after the transaction commits. */
    public static function savePlayerBackground(array $values, array $expected): array {
        return (new PlayerSettingsDao(\Synth\Bootstrap::db()))->saveBackground($values, $expected);
    }

    /** Read the preference and its database version together. */
    public static function favorites(): ?array {
        return FavoriteSettingsDao::current()->read();
    }

    /** Compare and transform the full list while the row is locked. */
    public static function changeFavorites(\Closure $change, bool $join): array {
        return FavoriteSettingsDao::current()->change($change, $join);
    }

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractConfigSetting $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** The setting's scope. */
    public function scope(): string
    {
        return $this->scope;
    }

    /** The setting's key within its scope. */
    public function key(): string
    {
        return $this->key;
    }

    /** The raw stored text, or null when the value is NULL. */
    public function value(): ?string
    {
        return $this->value;
    }

    /** The stored description ('' when none). */
    public function description(): string
    {
        return $this->description;
    }
}
