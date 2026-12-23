<?php

require_once __DIR__.'/synth_memory.php';
require_once dirname(__DIR__, 3).'/drivers/llm/Native/provider_stream.php';
require_once __DIR__.'/synth_diary_state.php';

// Keep independently bounded semantic and text-only pools so either source cannot evict the other's fallback.
function synth_memory_rank_text_candidates(array $rows, bool $hybrid=false): array
{
    usort($rows,static function(array $a,array $b) use($hybrid): int {
        if ($hybrid) {
            foreach (['mixed_distance','distance'] as $key) {
                $order=($a[$key] ?? INF)<=>($b[$key] ?? INF);if ($order!==0) return $order;
            }
        }
        $semanticOrder=$hybrid && ($a['distance'] ?? null)!==null;
        foreach ($semanticOrder ? ['gamets_truncated','rowid'] : ['rank_any','rank_all','gamets_truncated','rowid'] as $key) {
            $order=$b[$key]<=>$a[$key];if ($order!==0) return $order;
        }
        return strcmp($a['memory_source'],$b['memory_source']);
    });
    if (!$hybrid) return array_slice($rows,0,50);
    $semantic=[];$text=[];
    foreach ($rows as $row) {
        if ($row['distance']!==null) { if (count($semantic)<50) $semantic[]=$row; }
        elseif (count($text)<50) $text[]=$row;
    }
    return array_merge($semantic,$text);
}

// Both owned dialogue and journal queries use the same bounded pools without fabricated vector distances.
function synth_memory_candidate_query(string $source, bool $hybrid, bool $recent=false): string
{
    return \Synth\Core\DbManager\Dao\MemoryHistorySql::candidateQuery($source,$hybrid,$recent);
}

// Isolate optional diary timeouts so PostgreSQL does not discard the valid dialogue-memory transaction.
function synth_memory_query_diaries($db,string $query,array $parameters): array
{
    $rows=\Synth\Core\DbManager\Dao\MemorySummaryDao::current($db)->recallDiaries($query,$parameters);
    if ($rows!==null) return $rows;
    synth_protocol_assert_request_active();
    Logger::warn('Native diary recall query cancelled; continuing without this optional diary result.');
    return [];
}
// Every direct source must be visible to the current reader/save; never fall back to global summaries.
function synth_memory_recall($db, string $actor, array $terms, int $timeFloor = 0, ?array $embedding = null, bool $recent = false, int $scenes = 1): array
{
    if (empty(\Synth\Bootstrap::claimedRequest())) return [];
    $normalized = [];
    foreach ($terms as $term) {
        if (!is_string($term) || !preg_match_all('/[\p{L}\p{N}_]+/u',$term,$matches)) continue;
        foreach ($matches[0] as $word) {
            if (mb_strlen($word,'UTF-8')>=3 && strlen($word)<=128) $normalized[$word]=$word;
            if (count($normalized)>=32) break 2;
        }
    }
    if (!$recent && $embedding === null && $normalized === []) return [];
    $vector = $embedding === null ? null : synth_memory_vector_json($embedding);
    return $db->withNativeRequestLock(static function($connection,array $event) use ($db,$actor,$normalized,$timeFloor,$vector,$recent,$scenes) {
        if ($event !== (\Synth\Bootstrap::requestEvent()['json'] ?? null)) return [];
        $responseRole=synth_protocol_owned_response_role();
        // An empty actor otherwise defaults to the snapshot target, whose summaries are private.
        $rows=[];
        if ($responseRole==='npc' && trim($actor)!=='') {
            $query = \Synth\Core\DbManager\Dao\MemoryHistorySql::recallQuery(synth_memory_visible_batch_cte($db,$event,$actor),$vector!==null,$recent,$scenes);
            $rows = synth_memory_dao_call('Unable to read native memory',
                static fn() => \Synth\Core\DbManager\Dao\MemorySummaryDao::current($db)->recallCandidates($query,$timeFloor,implode(' | ',$normalized),implode(' & ',$normalized),$vector));
        } elseif ($responseRole!=='narrator' || $recent) {
            return [];
        }
        // Diary reflections are separate evidence, not short-term dialogue summaries or fabricated vectors.
        if (!$recent) {
            $readers=[];
            if ($responseRole==='narrator') {
                $readerId=\Synth\Core\DbManager\Dao\HistoryEventDao::current($db)->scopeReaderIdentityId(synth_protocol_history_cte($db,$event,'',null,true));
                if ($readerId>0) {
                    $readers[]=[$readerId,'narrator',false];
                    if (!filter_var(\Synth\Bootstrap::config('NARRATOR_ONLY_DIARY_ACCESS') ?? false,FILTER_VALIDATE_BOOLEAN)) $readers[]=[0,'npc',true];
                }
            } else {
                $readerId=\Synth\Core\DbManager\Dao\HistoryEventDao::current($db)->scopeReaderIdentityId(synth_protocol_history_cte($db,$event,$actor));
                if ($readerId>0) $readers[]=[$readerId,'npc',false];
            }
            foreach ($readers as [$readerId,$role,$allJournals]) {
                $query=\Synth\Core\DbManager\Dao\MemoryHistorySql::diaryRecallQuery(synth_diary_history_cte($db,$event,$readerId,$role,$allJournals),$vector!==null);
                $diaries=synth_memory_query_diaries($db,$query,[$timeFloor,implode(' | ',$normalized),implode(' & ',$normalized),$vector]);
                $rows=array_merge($rows,$diaries);
                $rows=synth_memory_rank_text_candidates($rows,$vector!==null);
            }
        }
        return $rows;
    },2000);
}
