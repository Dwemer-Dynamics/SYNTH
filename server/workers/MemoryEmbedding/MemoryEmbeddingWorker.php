<?php

/**
 * Adds MiniMe embeddings to memory summaries and diaries that were published without one.
 *
 * The memory and diary jobs no longer wait for MiniMe: they publish their
 * text, and this worker embeds it afterwards, one row per unit, outside any
 * transaction. A row is written only while it still has no vector and still
 * holds the embedded text. With embeddings switched off nothing is pending and
 * no call is made. When MiniMe answers nothing the run stops as failed, so the
 * supervisor backs off instead of retrying at once.
 */
declare(strict_types=1);

namespace Synth\Workers\MemoryEmbedding;

use RuntimeException;
use Synth\Core\Entities\System\DiaryResult;
use Synth\Core\Entities\System\MemorySummary;
use Synth\Managers\MemoryManager\MiniMe\MiniMeClient;
use Synth\Workers\RuntimeWorker;

final class MemoryEmbeddingWorker extends RuntimeWorker
{
    public const NAME = 'memory-embedding';

    private ?MiniMeClient $client = null;

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Adds MiniMe embeddings to memory summaries and diaries published without one.';
    }

    protected function countPending(object $db): int
    {
        if (!$this->client()->enabled()) {
            return 0;
        }

        return MemorySummary::countMissingEmbeddings() + DiaryResult::countMissingEmbeddings();
    }

    protected function runUnit(object $db): int
    {
        if (!$this->client()->enabled()) {
            return 0;
        }
        if (!$db->isTransactionIdle()) {
            throw new \LogicException('Memory embeddings require an idle database connection.');
        }
        foreach (MemorySummary::missingEmbeddings(1) as $row) {
            $vector = $this->vector(self::embeddingInput((string) $row['summary']));
            // A row changed meanwhile (edited, or embedded by another run) is skipped; the next unit takes the next row.
            MemorySummary::attachEmbedding((int) $row['id'], (string) $row['summary_sha256'], $vector);

            return 1;
        }
        foreach (DiaryResult::missingEmbeddings(1) as $row) {
            $vector = $this->vector((string) $row['content']);
            DiaryResult::attachEmbedding((int) $row['id'], (string) $row['content_sha256'], $vector);

            return 1;
        }

        return 0;
    }

    /**
     * The summary includes its own #Tags block, covered by the publication hash.
     * Expand hashtags such as #DiamondCity once, without modifying the saved text.
     */
    private static function embeddingInput(string $summary): string
    {
        $parts = preg_split('/^\h*#Tags:\h*/imu', $summary, 2);
        if (!isset($parts[1]) || trim($parts[1]) === '') {
            return $summary;
        }

        $tags = str_replace(['#', '_'], [' ', ' '], trim($parts[1]));
        $tags = preg_replace('/(?<=[\p{Ll}\p{N}])(?=\p{Lu})/u', ' ', $tags);
        $tags = trim((string) preg_replace('/\s+/u', ' ', (string) $tags));
        if ($tags === '') {
            return $summary;
        }
        $input = rtrim($parts[0]) . "\nTags: " . $tags;

        // A valid large summary must still fit the worker's original byte budget.
        return strlen($input) <= 65536 ? $input : $summary;
    }

    /**
     * Returns the vector of a text as JSON, or throws when MiniMe gives none.
     */
    private function vector(string $text): string
    {
        $vector = $this->client()->embed($text);
        if ($vector === null) {
            throw new RuntimeException('MiniMe returned no embedding.');
        }

        return json_encode($vector, JSON_THROW_ON_ERROR);
    }

    private function client(): MiniMeClient
    {
        return $this->client ??= new MiniMeClient();
    }
}
