<?php

// The core_profiles statements of the CoreProfile class (core/dbmanager/Characters): slot checks,
// row reads and writes, default NPC/narrator flag repair, the profile count and the connector lists for its foreign keys.
// Same SQL and literals on the same legacy session, so results are unchanged.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads and writes AI profile rows on one legacy session. */
final class ProfileRowsDao
{
    public function __construct(private readonly object $db) {}

    /** The profile holding this slot (its id), as fetchOne returns it. */
    public function slotHolder(mixed $slotVal): mixed
    {
        return $this->db->fetchOne("SELECT id FROM core_profiles WHERE slot=" . $slotVal . " LIMIT 1");
    }

    /** Another profile than $id holding this slot (its id), as fetchOne returns it. */
    public function otherSlotHolder(mixed $slotVal, mixed $id): mixed
    {
        return $this->db->fetchOne("SELECT id FROM core_profiles WHERE slot=" . $slotVal . " AND id<>" . $id . " LIMIT 1");
    }

    /** Inserts one profile row; what insertReturningId returns. */
    public function insert(string $table, array $filtered): mixed
    {
        return $this->db->insertReturningId($table, $filtered);
    }

    /** Every profile row by id, as fetchAll returns them. */
    public function all(string $table): mixed
    {
        $query = "SELECT * FROM {$table} ORDER BY id ASC";
        return $this->db->fetchAll($query);
    }

    /** The first default NPC profile row, as fetchOne returns it. */
    public function defaultNpc(string $table): mixed
    {
        $query = "SELECT * FROM {$table} where default_npc='1' ORDER BY id ASC";
        return $this->db->fetchOne($query);
    }

    /** The first default narrator profile row, as fetchOne returns it. */
    public function defaultNarrator(string $table): mixed
    {
        $query = "SELECT * FROM {$table} where default_narrator='1' ORDER BY id ASC";
        return $this->db->fetchOne($query);
    }

    /** One profile row by id, as fetchOne returns it. */
    public function byId(string $table, mixed $id): mixed
    {
        $query = "SELECT * FROM {$table} WHERE id = {$id} LIMIT 1";
        return $this->db->fetchOne($query);
    }

    /** One profile row by slot, as fetchOne returns it. */
    public function bySlot(string $table, mixed $slot): mixed
    {
        $query = "SELECT * FROM {$table} WHERE slot = {$slot} LIMIT 1";
        return $this->db->fetchOne($query);
    }

    /** Updates one profile row by id; what updateRow returns. */
    public function updateById(string $table, array $filtered, mixed $id): mixed
    {
        $where = "id = {$id}";
        return $this->db->updateRow($table, $filtered, $where);
    }

    /** Deletes one profile row by id; what delete returns. */
    public function deleteById(string $table, mixed $id): mixed
    {
        return $this->db->delete($table, "id = {$id}");
    }

    /** Clears every default NPC flag; what query returns. */
    public function clearDefaultNpc(string $table): mixed
    {
        return $this->db->query("UPDATE {$table} SET default_npc = '0' WHERE default_npc = '1'");
    }

    /** Sets the default NPC flag on one profile; what query returns. */
    public function setDefaultNpc(string $table, mixed $id): mixed
    {
        return $this->db->query("UPDATE {$table} SET default_npc = '1' WHERE id = {$id}");
    }

    /** Clears every default narrator flag; what query returns. */
    public function clearDefaultNarrator(string $table): mixed
    {
        return $this->db->query("UPDATE {$table} SET default_narrator = '0' WHERE default_narrator = '1'");
    }

    /** Sets the default narrator flag on one profile; what query returns. */
    public function setDefaultNarrator(string $table, mixed $id): mixed
    {
        return $this->db->query("UPDATE {$table} SET default_narrator = '1' WHERE id = {$id}");
    }

    /** Clears the default NPC flag on every profile but this one; what query returns. */
    public function clearDefaultNpcExcept(string $table, mixed $changedId): mixed
    {
        return $this->db->query("UPDATE {$table} SET default_npc = '0' WHERE id <> {$changedId}");
    }

    /** Clears the default narrator flag on every profile but this one; what query returns. */
    public function clearDefaultNarratorExcept(string $table, mixed $changedId): mixed
    {
        return $this->db->query("UPDATE {$table} SET default_narrator = '0' WHERE id <> {$changedId}");
    }

    /** The lowest profile id row, as fetchOne returns it. */
    public function firstId(string $table): mixed
    {
        return $this->db->fetchOne("SELECT id FROM {$table} ORDER BY id ASC LIMIT 1");
    }

    /** The lowest default NPC profile id row, as fetchOne returns it. */
    public function firstDefaultNpcId(string $table): mixed
    {
        return $this->db->fetchOne("SELECT id FROM {$table} WHERE default_npc = '1' ORDER BY id ASC LIMIT 1");
    }

    /** The lowest default narrator profile id row, as fetchOne returns it. */
    public function firstDefaultNarratorId(string $table): mixed
    {
        return $this->db->fetchOne("SELECT id FROM {$table} WHERE default_narrator = '1' ORDER BY id ASC LIMIT 1");
    }

    /** The profile count row (c), as fetchOne returns it. */
    public function countRow(string $table): mixed
    {
        return $this->db->fetchOne("SELECT COUNT(*) AS c FROM {$table}");
    }

    /** Empties the profile table; what truncate returns. */
    public function truncate(string $table, mixed $restart, mixed $cascade): mixed
    {
        return $this->db->truncate($table, $restart, $cascade);
    }

    /** The session's last error text. */
    public function lastError(): mixed
    {
        return $this->db->GetLastError();
    }

    /** The id and label rows of a foreign key's table (LLM connectors fall back to model), as fetchAll returns them. */
    public function fkRows(string $table): mixed
    {
        // For LLM-backed fields, prefer connector label; fallback to model if label is empty
        if ($table === 'core_llm_connector') {
            $query = "SELECT id, COALESCE(NULLIF(label,''), model) AS label FROM {$table} ORDER BY id ASC";
        } else {
            $query = "SELECT id, label FROM {$table} ORDER BY id ASC";
        }
        return $this->db->fetchAll($query);
    }
}
