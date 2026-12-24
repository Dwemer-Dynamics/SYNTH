<?php

require_once dirname(__DIR__, 3).'/lib' . '/../lib/autoload.php';
if (!function_exists('synthGetVisibleEventLogExcludedTypes')) {
    function synthGetVisibleEventLogExcludedTypes()
    {
        return [
            'prechat',
            'rechat',
            'request',
            'user_input',
            'infosave',
            'init',
            'playerinfo',
            'world_context',
            'nearby_actors',
            'nearby_items',
            'points_of_interest',
            'status_msg',
            'region',
        ];
    }
}

if (!function_exists('synthGetEventLogUiOrderBy')) {
    function synthGetEventLogUiOrderBy()
    {
        return "localts DESC, rowid DESC, gamets DESC, ts DESC";
    }
}

if (!function_exists('synthEventLogExcludedTypeList')) {
    // The visible event log's excluded types plus any extra ones, without duplicates.
    function synthEventLogExcludedTypeList($additionalExcludedTypes = [])
    {
        return array_values(array_unique(array_merge(
            synthGetVisibleEventLogExcludedTypes(),
            is_array($additionalExcludedTypes) ? $additionalExcludedTypes : []
        )));
    }
}

if (!function_exists('synthBuildVisibleEventLogWhereClause')) {
    function synthBuildVisibleEventLogWhereClause($db, $selectedType = '', $additionalExcludedTypes = [])
    {
        $excludedTypes = array_values(array_unique(array_merge(
            synthGetVisibleEventLogExcludedTypes(),
            is_array($additionalExcludedTypes) ? $additionalExcludedTypes : []
        )));
        return \Synth\Core\DbManager\Dao\ContextEventDao::current($db)->visibleWhereSql($excludedTypes, trim((string)$selectedType));
    }
}

if (!function_exists('synthBuildNpcEventLogPeopleWhereClause')) {
    // Match one NPC token without allowing partial-name matches or far-away audience markers.
    function synthBuildNpcEventLogPeopleWhereClause($db, $npcName, $peopleColumn = 'people')
    {
        $peopleColumn = trim((string)$peopleColumn);
        if (!preg_match('/^(?:[A-Za-z_][A-Za-z0-9_]*\.)?[A-Za-z_][A-Za-z0-9_]*$/', $peopleColumn)) {
            $peopleColumn = 'people';
        }

        return \Synth\Core\DbManager\Dao\ContextEventDao::current($db)->peopleMatchSql(trim((string)$npcName), $peopleColumn);
    }
}

if (!function_exists('synthGetVisibleEventLogTypes')) {
    function synthGetVisibleEventLogTypes($db, $additionalExcludedTypes = [])
    {
        return \Synth\Core\DbManager\Dao\ContextEventDao::current($db)->visibleTypeCounts(synthEventLogExcludedTypeList($additionalExcludedTypes));
    }
}

if (!function_exists('synthNormalizeEventLogTypeList')) {
    function synthNormalizeEventLogTypeList($types)
    {
        if (!is_array($types)) {
            return [];
        }

        $normalized = [];
        foreach ($types as $type) {
            $type = trim((string)$type);
            if ($type === '') {
                continue;
            }
            $normalized[$type] = $type;
        }

        return array_values($normalized);
    }
}

if (!function_exists('synthGetPersistedEventLogHiddenTypes')) {
    function synthGetPersistedEventLogHiddenTypes($db)
    {
        $confKey = 'synth_eventlog_hidden_types';
        $rawValue = trim((string)\Synth\Managers\ConfigManager\ConfigManager::shared()->get('conf', $confKey, ''));
        if ($rawValue === '') {
            return [];
        }

        $decoded = json_decode($rawValue, true);
        if (is_array($decoded)) {
            return synthNormalizeEventLogTypeList($decoded);
        }

        return synthNormalizeEventLogTypeList(explode(',', $rawValue));
    }
}

if (!function_exists('synthSavePersistedEventLogHiddenTypes')) {
    function synthSavePersistedEventLogHiddenTypes($db, $types)
    {
        $confKey = 'synth_eventlog_hidden_types';
        $normalizedTypes = synthNormalizeEventLogTypeList($types);

        if (empty($normalizedTypes)) {
            \Synth\Managers\ConfigManager\ConfigManager::shared()->delete('conf', $confKey);
            return true;
        }

        return \Synth\Managers\ConfigManager\ConfigManager::shared()->set('conf', $confKey, json_encode(array_values($normalizedTypes), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}

if (!function_exists('synthDeleteLatestVisibleEventLogRows')) {
    function synthDeleteLatestVisibleEventLogRows($db, $deleteCount, $selectedType = '', $additionalExcludedTypes = [])
    {
        $deleteCount = intval($deleteCount);
        if (!in_array($deleteCount, [20, 50, 100], true)) {
            return [
                'ok' => false,
                'deleted_count' => 0,
                'message' => 'Unsupported delete count.',
            ];
        }

        $events = \Synth\Core\DbManager\Dao\ContextEventDao::current($db);
        $targetRowids = $events->latestVisibleRowids(synthEventLogExcludedTypeList($additionalExcludedTypes), trim((string)$selectedType), $deleteCount);
        if (!empty($targetRowids)) {
            $events->deleteRowids($targetRowids);
        }

        return [
            'ok' => true,
            'deleted_count' => count($targetRowids),
            'requested_count' => $deleteCount,
            'message' => 'Deleted latest visible events.',
        ];
    }
}

if (!function_exists('synthDeleteEventLogRow')) {
    function synthDeleteEventLogRow($db, $rowId)
    {
        $rowId = intval($rowId);
        if ($rowId <= 0) {
            return [
                'ok' => false,
                'deleted_count' => 0,
                'message' => 'Invalid event row.',
            ];
        }

        $events = \Synth\Core\DbManager\Dao\ContextEventDao::current($db);
        if (!$events->visibleRowExists($rowId, synthEventLogExcludedTypeList([]))) {
            return [
                'ok' => true,
                'rowid' => $rowId,
                'deleted_count' => 0,
                'message' => 'Event is no longer available.',
            ];
        }

        try {
            $events->deleteRowids([$rowId]);
        } catch (Throwable $error) {
            return [
                'ok' => false,
                'rowid' => $rowId,
                'deleted_count' => 0,
                'message' => 'Failed to delete event.',
            ];
        }

        return [
            'ok' => true,
            'rowid' => $rowId,
            'deleted_count' => 1,
            'message' => 'Event deleted.',
        ];
    }
}
