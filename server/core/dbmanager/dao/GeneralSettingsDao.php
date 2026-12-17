<?php

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Doctrine\EntityManagerFactory;

require_once dirname(__DIR__).'/EntityManagerFactory.php';

// Stored server-wide general settings on one legacy sql session. The reads live in ConfigSettingDao; this class only binds
// that DAO to the caller's session, so each instance reads on the session it was built with.
class GeneralSettingsDao
{
    private ?ConfigSettingDao $dao = null;

    public function __construct(private $db) {}

    /** Raw stored value, or null when the setting has no row. */
    public function value(string $id): ?string
    {
        return $this->dao()->value('general', $id);
    }

    /** Raw stored values for the named settings that have a row, in one read; throws when unreadable. */
    public function values(array $ids): array
    {
        return $this->dao()->values('general', $ids);
    }

    /** A DAO bound to this legacy session. */
    public static function current(object $db): self
    {
        return new self($db);
    }

    // The rows lib/settings.php reads and writes without ConfigManager (a session stand-in without a catalogue connection).
    // They run on the legacy session itself (fetchOne, fetchAll, execQuery), so their results and failures are unchanged.

    /** One general setting as id, value, description and updated_at; [] when there is none. */
    public function legacyRow(string $id): array
    {
        $query = "SELECT config_key AS id, config_value AS value, description, updated_at FROM public.core_config_setting WHERE scope = 'general' AND config_key = " . $this->db->escapeLiteral($id) . " LIMIT 1";
        $row = $this->db->fetchOne($query);
        return is_array($row) ? $row : [];
    }

    /** Every general setting as id, value, description and updated_at, by id. */
    public function legacyRows(): mixed
    {
        return $this->db->fetchAll("SELECT config_key AS id, config_value AS value, description, updated_at FROM public.core_config_setting WHERE scope = 'general' ORDER BY config_key ASC");
    }

    /** Inserts or replaces one general setting's value (and its description unless null); false when the statement failed. */
    public function legacyUpsert(string $id, string $value, ?string $description): bool
    {
        if (trim($id) === 'player.spectator' || str_contains($id, "\0")) {
            return false;
        }

        $valueLiteral = $this->db->escapeLiteral($value);
        $descriptionSql = ($description === null)
            ? "description"
            : $this->db->escapeLiteral($description);

        $query = "
            INSERT INTO public.core_config_setting (scope, config_key, config_value, description, updated_at)
            VALUES ('general', " . $this->db->escapeLiteral($id) . ", {$valueLiteral}, " . (($description === null) ? "''" : $descriptionSql) . ", CURRENT_TIMESTAMP)
            ON CONFLICT (scope, config_key) DO UPDATE SET
                config_value = EXCLUDED.config_value,
                description = " . (($description === null) ? "public.core_config_setting.description" : "EXCLUDED.description") . ",
                updated_at = CURRENT_TIMESTAMP
        ";

        return $this->db->execQuery($query) !== false;
    }

    /** Sets one general setting's description, adding an empty-valued row when there is none; false when the statement failed. */
    public function legacyUpsertDescription(string $id, string $description): bool
    {
        if (trim($id) === 'player.spectator' || str_contains($id, "\0")) {
            return false;
        }

        $query = "
            INSERT INTO public.core_config_setting (scope, config_key, config_value, description, updated_at)
            VALUES ('general', " . $this->db->escapeLiteral($id) . ", '', " . $this->db->escapeLiteral($description) . ", CURRENT_TIMESTAMP)
            ON CONFLICT (scope, config_key) DO UPDATE SET
                description = EXCLUDED.description,
                updated_at = CURRENT_TIMESTAMP
        ";

        return $this->db->execQuery($query) !== false;
    }

    private function dao(): ConfigSettingDao
    {
        // Building the EntityManager loads the Composer autoloader before any Doctrine class is named.
        return $this->dao ??= ConfigSettingDao::using(EntityManagerFactory::forSharedSession($this->db));
    }
}
