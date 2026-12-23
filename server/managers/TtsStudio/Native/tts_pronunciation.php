<?php

require_once dirname(__DIR__, 3).'/lib' . '/PronunciationDictionary.php';

// Provide Fallout pronunciations when the database has not been migrated yet.
function synthDefaultTtsPronunciationEntries(): array
{
    // Split compounds and expand titles only in speech. Keep canonical subtitles and history.
    return [
        ['source_text' => 'Dogmeat', 'spoken_text' => 'Dog Meat', 'oghma_tags' => ''],
        ['source_text' => 'Goodneighbor', 'spoken_text' => 'Good Neighbor', 'oghma_tags' => ''],
        ['source_text' => 'Mr. Handy', 'spoken_text' => 'Mister Handy', 'oghma_tags' => ''],
        ['source_text' => 'Pip-Boy', 'spoken_text' => 'Pip Boy', 'oghma_tags' => ''],
        ['source_text' => 'radroach', 'spoken_text' => 'rad roach', 'oghma_tags' => ''],
        ['source_text' => 'radroaches', 'spoken_text' => 'rad roaches', 'oghma_tags' => ''],
    ];
}

// Add missing built-in entries without changing user data.
function synthEnsureTtsPronunciationDictionary(): bool
{
    if (!\Synth\Bootstrap::has('db') || !\Synth\Bootstrap::db()) {
        return false;
    }

    $dao = new \Synth\Core\DbManager\Dao\PronunciationDictionaryDao(\Synth\Bootstrap::db());
    foreach (synthDefaultTtsPronunciationEntries() as $entry) {
        if (!$dao->seedBuiltin($entry['source_text'], $entry['spoken_text'], $entry['oghma_tags'])) {
            return false;
        }
    }

    return true;
}

final class SynthTtsPronunciationDictionary
{
    private const TABLE = 'core_tts_pronunciation';
    private ?bool $available = null;

    public function isAvailable(): bool
    {
        if ($this->available !== null) {
            return $this->available;
        }
        if (!\Synth\Bootstrap::has('db') || !\Synth\Bootstrap::db()
            || !method_exists(\Synth\Bootstrap::db(), 'escapeLiteral')
            || !method_exists(\Synth\Bootstrap::db(), 'fetchOne')) {
            return $this->available = false;
        }

        return $this->available = $this->dao()->tableExists();
    }

    public function getRows(string $tagFilter = ''): array
    {
        if (!$this->isAvailable()) {
            return array_map(static function (array $entry): array {
                return $entry + [
                    'id' => 0,
                    'npc_names' => '',
                    'races' => '',
                    'is_builtin' => true,
                    'enabled' => true,
                ];
            }, synthDefaultTtsPronunciationEntries());
        }

        $rows = $this->dao()->rows();
        $tagFilter = strtolower(trim($tagFilter));
        if ($tagFilter === '') {
            return $rows;
        }

        return array_values(array_filter($rows, static function (array $row) use ($tagFilter): bool {
            if (synthTtsPronunciationBoolean($row['is_builtin'] ?? false)) {
                return true;
            }
            return in_array($tagFilter, synthTtsPronunciationNormalizeTags($row['oghma_tags'] ?? ''), true);
        }));
    }

    public function getAvailableTags(): array
    {
        $tags = [];
        foreach ($this->getRows() as $row) {
            if (synthTtsPronunciationBoolean($row['is_builtin'] ?? false)) {
                continue;
            }
            foreach (synthTtsPronunciationNormalizeTags($row['oghma_tags'] ?? '') as $tag) {
                $tags[$tag] = $tag;
            }
        }
        natcasesort($tags);
        return array_values($tags);
    }

    public function saveCustom(
        ?int $id,
        string $source,
        string $spoken,
        string $npcNames,
        string $races,
        string $oghmaTags,
        bool $enabled
    ): bool
    {
        if (!$this->isAvailable()) {
            return false;
        }

        $source = trim($source);
        $spoken = trim($spoken);
        if ($source === '' || $spoken === '' || strlen($source) > 120 || strlen($spoken) > 240) {
            return false;
        }

        $normalizedNames = implode(', ', array_slice(synthTtsPronunciationNormalizeScopeValues($npcNames), 0, 32));
        $normalizedRaces = implode(', ', array_slice(synthTtsPronunciationNormalizeScopeValues($races), 0, 32));
        $normalizedTags = implode(', ', array_slice(synthTtsPronunciationNormalizeTags($oghmaTags), 0, 32));
        return $this->dao()->saveCustom($id, $source, $spoken, substr($normalizedNames, 0, 512),
            substr($normalizedRaces, 0, 512), substr($normalizedTags, 0, 512), $enabled);
    }

    public function setEnabled(int $id, bool $enabled): bool
    {
        if ($id <= 0 || !$this->isAvailable()) {
            return false;
        }

        return $this->dao()->setEnabled($id, $enabled);
    }

    public function deleteCustom(int $id): bool
    {
        if ($id <= 0 || !$this->isAvailable()) {
            return false;
        }

        return $this->dao()->deleteCustom($id);
    }

    private function dao(): \Synth\Core\DbManager\Dao\PronunciationDictionaryDao
    {
        return new \Synth\Core\DbManager\Dao\PronunciationDictionaryDao(\Synth\Bootstrap::db());
    }
}

// The rule logic lives in Synth\Lib\PronunciationDictionary; these functions are the thin hooks the legacy callers use.
function synthTtsPronunciationBoolean($value): bool
{
    return \Synth\Lib\PronunciationDictionary::truthy($value);
}

function synthTtsPronunciationNormalizeTags($tags): array
{
    return \Synth\Lib\PronunciationDictionary::normalizeTags($tags);
}

function synthTtsPronunciationNormalizeScopeValues($values): array
{
    return \Synth\Lib\PronunciationDictionary::normalizeScopeValues($values);
}

function synthTtsPronunciationValueMatches(string $value, array $allowedValues): bool
{
    return \Synth\Lib\PronunciationDictionary::valueMatches($value, $allowedValues);
}

// Require every populated speaker filter while allowing alternatives within each filter.
function synthTtsPronunciationEntryAllows(
    array $entry,
    ?array $knowledgeTags = null,
    string $npcName = '',
    string $race = ''
): bool
{
    return \Synth\Lib\PronunciationDictionary::entryAllows($entry, $knowledgeTags, $npcName, $race);
}

// Resolve active rows with custom scoped entries taking priority over global defaults.
function synthTtsPronunciationEntries(
    ?array $rows = null,
    ?array $knowledgeTags = null,
    string $npcName = '',
    string $race = ''
): array
{
    if ($rows === null) {
        static $cachedRows = null;
        if ($cachedRows === null) {
            $cachedRows = (new SynthTtsPronunciationDictionary())->getRows();
        }
        $rows = $cachedRows;
        if (!(\Synth\Bootstrap::config('TTS_BUILTIN_PRONUNCIATIONS') ?? true)) {
            $rows = array_filter($rows, static fn(array $row): bool => !synthTtsPronunciationBoolean($row['is_builtin'] ?? false));
        }
    }

    return \Synth\Lib\PronunciationDictionary::resolve($rows, $knowledgeTags, $npcName, $race);
}

function synthApplyTtsPronunciationDictionary(
    string $text,
    ?array $rows = null,
    ?array $knowledgeTags = null,
    string $npcName = '',
    string $race = ''
): string {
    if ($text === '' || !empty(\Synth\Bootstrap::config('SYNTH_TTS_PRONUNCIATION_BYPASS'))) {
        return $text;
    }

    return \Synth\Lib\PronunciationDictionary::apply($text, synthTtsPronunciationEntries($rows, $knowledgeTags, $npcName, $race));
}
