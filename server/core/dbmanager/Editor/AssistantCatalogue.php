<?php

declare(strict_types=1);

namespace Synth\Core\DbManager\Editor;

use Doctrine\DBAL\Connection;
use Synth\Core\DbManager\Connectors\TTSConnector;
use Synth\Core\Doctrine\SharedSessionDriver;

final class AssistantCatalogue
{
    public function __construct(private readonly Connection $db)
    {
    }

    /** Keep the revision check, connector validation and ConfigManager batch on one session. */
    public function snapshot(bool $write, callable $edit): array
    {
        $work = function () use ($write, $edit): array {
            if ($write) {
                // Serialize even the first save, when there are no settings rows to lock.
                $this->db->executeStatement("SET LOCAL lock_timeout = '2s'");
                $this->db->executeStatement('LOCK TABLE public.core_config_setting IN SHARE ROW EXCLUSIVE MODE');
            } else {
                $this->db->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            }

            $choices = $versions = [];
            $speech = new TTSConnector();
            foreach (['llm', 'tts'] as $kind) {
                $choices[$kind] = [];
                $drivers = ConnectorReadiness::driverNames($kind);
                $rows = $this->db->fetchAllAssociative(
                    "SELECT id, label, driver, xmin::text AS version FROM public.core_{$kind}_connector ORDER BY id"
                    . ($write ? ' FOR SHARE' : '')
                );
                foreach ($rows as $row) {
                    $id = (int) $row['id'];
                    $driver = $kind === 'tts' ? $speech->normalizeDriverValue($row['driver']) : $row['driver'];
                    $disabled = $driver === 'none' || !in_array($driver, $drivers, true);
                    $versions[$kind][$id] = [$row['version'], $disabled];
                    $choices[$kind][] = [
                        'id' => $id,
                        'label' => trim((string) $row['label']) ?: strtoupper($kind) . ' #' . $id,
                        'disabled' => $disabled,
                    ];
                }
            }

            return $edit($choices, $versions);
        };
        $driver = $this->db->getDriver();
        return $driver instanceof SharedSessionDriver
            ? $driver->session()->withManagementTransaction($work)
            : $this->db->transactional($work);
    }

    /** Row versions also detect a value changed and then restored by another editor. */
    public function revision(array $settings, array $versions): string
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT config_key, xmin::text AS version FROM public.core_config_setting
             WHERE scope = 'general' AND config_key LIKE 'assistant.%' ORDER BY config_key"
        );
        return hash('sha256', json_encode([$settings, $rows, $versions], JSON_THROW_ON_ERROR));
    }
}
