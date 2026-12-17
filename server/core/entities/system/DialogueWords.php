<?php

// Aggregate the loaded player's recorded public dialogue for Home. Never return the source lines.
declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\HistoryEventDao;

final class DialogueWords {
    private const STOP_WORDS = 'the be to of and a in that have i it for not on with he as you do at this but his by from they we say her she or an will my one all would there their what so up out if about who get which go me when make can like time no just him know take people into year your good some could them see other than then now look only come its over think also back after use two how our work first well way even new want because any these give day most us im ive are was been had has yes no ok okay oh ah hmm uh er um whats thats youre dont cant wont shouldnt couldnt wouldnt lets theres heres wheres whos nobodys everybodys talking talk said says tell told went gone coming going doing done being having getting putting taking making finding found made put took got get goes went come came goes going';

    /** Count the entire selected sample before trimming the display list. Missing scope is distinct from silence. */
    public static function read(object $db): ?array {
        $sample = HistoryEventDao::shared()->dashboardDialogue($db);
        if ($sample === null) {
            return null;
        }
        $stop = array_fill_keys(explode(' ', self::STOP_WORDS), true);
        $counts = [];
        $bytes = $total = 0;
        foreach ($sample['lines'] as $line) {
            $bytes += strlen($line);
            // SYNTH embeds speaker and listener labels in the line. Preserve colons within the utterance.
            $text = html_entity_decode($line, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $text = preg_replace('/\{[^{}]*\}|\([^()]+\)/', '', $text);
            $text = preg_replace('/^[^:\n]{1,128}:/', '', trim($text));
            $text = preg_replace("/[^a-z0-9_\\s']/", '', strtolower($text));
            // Walk one token at a time so a punctuation-heavy line cannot allocate millions of array entries.
            $offset = 0;
            while (($found = preg_match('/[a-z0-9_]+/', $text, $match, PREG_OFFSET_CAPTURE, $offset)) === 1) {
                [$word, $start] = $match[0];
                $offset = $start + strlen($word);
                if (strlen($word) <= 2 || isset($stop[$word])) {
                    continue;
                }
                if (strlen($word) > 256 || (!isset($counts[$word]) && count($counts) >= 100000)) {
                    throw new \LengthException('Dialogue vocabulary exceeds the processing limit.');
                }
                $counts[$word] = ($counts[$word] ?? 0) + 1;
                ++$total;
            }
            if ($found === false) {
                throw new \RuntimeException('Dialogue analysis failed.');
            }
        }
        // Stable frequency sort retains bytewise alphabetical order for ties, including numeric strings.
        ksort($counts, SORT_STRING);
        arsort($counts, SORT_NUMERIC);
        $items = [];
        foreach (array_slice($counts, 0, 100, true) as $word => $count) {
            $items[] = ['text' => (string) $word, 'count' => $count];
        }
        return [
            'scope' => 'loaded_player_public_dialogue', 'playthrough_id' => $sample['playthrough_id'],
            'load_id' => $sample['load_id'], 'sample_limit' => 10000, 'sampled_lines' => count($sample['lines']),
            'sample_bytes' => $bytes, 'counted_words' => $total, 'distinct_words' => count($counts), 'items' => $items,
        ];
    }
}
