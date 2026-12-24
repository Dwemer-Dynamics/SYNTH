<?php

require_once dirname(__DIR__, 3).'/managers/Relationships/Legacy/RelationshipManager.php';

if (!function_exists('synthRelationshipSettingEnabled')) {
    function synthRelationshipSettingEnabled($value = null): bool
    {
        if (func_num_args() === 0) {
            $value = \Synth\Bootstrap::config('RELATIONSHIP_SYSTEM_ENABLED') ?? true;
        }

        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }

        return in_array(strtolower(trim((string)$value)), ['1', 'true', 'yes', 'on'], true);
    }
}
if (!function_exists('synthRelationshipUsesDedicatedConnector')) {
    function synthRelationshipUsesDedicatedConnector($value = null): bool
    {
        if (func_num_args() === 0) {
            return synthRelationshipSettingEnabled() && \Synth\Managers\Relationships\RelationshipSettings::connectorId() !== null;
        }

        return synthRelationshipSettingEnabled() && intval($value) > 0;
    }
}

if (!function_exists('synthRelationshipCompletedText')) {
    function synthRelationshipCompletedText(array $lines): string
    {
        $clean = [];
        foreach ($lines as $line) {
            $line = trim((string)$line);
            if ($line !== '') {
                $clean[] = $line;
            }
        }

        return trim(implode(' ', $clean));
    }
}

if (!function_exists('synthRelationshipProcessInlineCompletedResponse')) {
    function synthRelationshipProcessInlineCompletedResponse(
        array $lines,
        string $npcName,
        ?callable $parser = null
    ): string {
        $fullResponse = synthRelationshipCompletedText($lines);
        if (!synthRelationshipSettingEnabled()
            || synthRelationshipUsesDedicatedConnector()
            || $fullResponse === ''
            || trim($npcName) === ''
            || strcasecmp(trim($npcName), 'The Narrator') === 0) {
            return $fullResponse;
        }

        $parser = $parser ?? [RelationshipManager::class, 'parseChanges'];
        return (string)$parser($fullResponse, trim($npcName));
    }
}
