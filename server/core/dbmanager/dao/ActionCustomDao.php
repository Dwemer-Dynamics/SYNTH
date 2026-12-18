<?php

// Catalog reads and transactional editor writes for core_action_custom.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractActionCustom;

/** Reads custom actions and applies editor changes. */
final class ActionCustomDao
{
    use UsesEntityManager;

    /** Serialize prompt-name checks across codes, including the first override. Ordinary reads remain concurrent. */
    public function withCatalogLock(\Closure $edit, bool $lockBase = false): array {
        return $this->inTransaction(function () use ($edit, $lockBase): array {
            if ($lockBase) {
                $this->connection()->executeStatement('LOCK TABLE public.core_action IN SHARE MODE');
            }
            $this->connection()->executeStatement('LOCK TABLE public.core_action_custom IN SHARE ROW EXCLUSIVE MODE');

            return $edit();
        });
    }

    /** The view hides case variants of a base code behind a custom row. Check both sources directly. */
    public function storedCodes(): array {
        return $this->connection()->fetchFirstColumn(
            'SELECT code_name FROM public.core_action UNION ALL SELECT code_name FROM public.core_action_custom'
        );
    }

    /** Copy defaults only on creation. The combined view supplies the locked current values for omitted fields. */
    public function patchCatalog(string $code, array $changes, ?array $defaults = null): bool {
        // A declaration without a stored source can only create a new override. Never replace a competing row.
        if ($defaults !== null) {
            return $this->connection()->executeStatement(
                'INSERT INTO public.core_action_custom
                    (code_name, action_name, description, return_message, is_activated, available_to_npc,
                     available_to_followers, available_to_narrator, parameters_json, metadata, game_function,
                     import_version, script_proxy_program)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $code, $changes['action_name'] ?? $defaults['action_name'],
                    $changes['description'] ?? $defaults['description'],
                    $changes['return_message'] ?? $defaults['return_message'],
                    ($changes['activated'] ?? $defaults['is_activated']) ? 't' : 'f',
                    $defaults['available_to_npc'] ? 't' : 'f', $defaults['available_to_followers'] ? 't' : 'f',
                    $defaults['available_to_narrator'] ? 't' : 'f',
                    json_encode($defaults['parameters_json'], JSON_THROW_ON_ERROR),
                    json_encode($defaults['metadata'], JSON_THROW_ON_ERROR),
                    $defaults['game_function'] ? 't' : 'f', $defaults['import_version'],
                    json_encode($defaults['script_proxy_program'], JSON_THROW_ON_ERROR),
                ]
            ) === 1;
        }

        return $this->connection()->executeStatement(
            'INSERT INTO public.core_action_custom
                (code_name, action_name, description, return_message, is_activated, available_to_npc,
                 available_to_followers, available_to_narrator, parameters_json, metadata, game_function,
                 import_version, script_proxy_program)
             SELECT code_name, COALESCE(?, action_name), COALESCE(?, description), COALESCE(?, return_message),
                    COALESCE(CAST(? AS boolean), is_activated), available_to_npc, available_to_followers,
                    available_to_narrator, parameters_json, metadata, game_function, import_version, script_proxy_program
             FROM synth.combined_core_action WHERE code_name = ?
             ON CONFLICT (code_name) DO UPDATE SET
                action_name = EXCLUDED.action_name, description = EXCLUDED.description,
                return_message = EXCLUDED.return_message, is_activated = EXCLUDED.is_activated, updated_at = NOW()',
            [$changes['action_name'] ?? null, $changes['description'] ?? null, $changes['return_message'] ?? null,
                isset($changes['activated']) ? ($changes['activated'] ? 't' : 'f') : null, $code]
        ) === 1;
    }

    /** One row by its primary key, or null. */
    public function find(int $id): ?AbstractActionCustom
    {
        return $this->fresh()->find(AbstractActionCustom::class, $id);
    }

    /** Rows ordered by primary key, at most $limit. @return list<AbstractActionCustom> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractActionCustom::class)->findBy([], ['id' => 'ASC'], max(1, $limit)));
    }

    /**
     * Every row's catalog columns as stored (JSON columns as text), ordered by code name. Read by the Action Catalog.
     *
     * @return list<array<string, mixed>>
     */
    public function catalogRows(): array
    {
        return $this->connection()->fetchAllAssociative(
            'SELECT code_name,action_name,description,return_message,available_to_npc,available_to_followers,available_to_narrator,is_activated,parameters_json,metadata,game_function FROM public.core_action_custom ORDER BY code_name'
        );
    }
}
