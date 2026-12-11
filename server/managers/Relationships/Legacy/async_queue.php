<?php
/**
 * RELATIONSHIP SYSTEM - Async Queue
 *
 * Implements deferred relationship evaluation to prevent blocking the main request.
 *
 * FLOW:
 * 1. postrequest.php queues evaluation data (non-blocking)
 * 2. context.php (next request) processes the queue before building context
 * 3. Relationship context is ready for the AI prompt
 *
 * This means evaluations are processed on the NEXT conversation turn,
 * but before context injection - so the AI always has current relationship data.
 *
 * Queue storage: Database table for persistence across requests
 */

// Ensure Logger is available
require_once \Synth\Bootstrap::enginePath() . "lib/legacy_logger.php";

/**
 * Queue a relationship evaluation for async processing
 *
 * @param array $evalData Array containing:
 *   - npc_id: The NPC ID
 *   - npc_name: The NPC name
 *   - npc_response: What the NPC said
 *   - context: Additional context (events, player action, etc)
 *   - is_npc2npc: Whether this is NPC-to-NPC conversation
 *   - listener_npc_id: For NPC-to-NPC conversations
 *   - listener_name: For NPC-to-NPC conversations
 */
function _relQueueEvaluation($evalData) {
    if (!\Synth\Bootstrap::has('db') || !\Synth\Bootstrap::db()) {
        Logger::warn("[REL-ASYNC] Cannot queue: no database connection");
        return false;
    }

    $npcId = $evalData['npc_id'] ?? 0;
    $npcName = $evalData['npc_name'] ?? 'Unknown';
    $listenerNpcId = $evalData['listener_npc_id'] ?? null;
    $listenerName = $evalData['listener_name'] ?? null;

    // Track whether this evaluation has player action (for smart upsert priority)
    $hasPlayerAction = !empty($evalData['has_player_action']);

    $queueData = [
        'npc_id' => $npcId,
        'npc_name' => $npcName,
        'dialogue' => $evalData['npc_response'] ?? '',
        'context' => $evalData['context'] ?? [],
        'is_npc2npc' => $evalData['is_npc2npc'] ?? false,
        'listener_npc_id' => $listenerNpcId,
        'listener_name' => $listenerName,
        'has_player_action' => $hasPlayerAction,
        'queued_at' => date('Y-m-d H:i:s')
    ];

    $jsonData = json_encode($queueData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    // Use a simple key-value approach in a cache table or create our own
    // For simplicity, use the existing infrastructure
    try {
        // SMART UPSERT: Player action evaluations have priority over NPC-initiated ones, so NPC chatter never
        // overwrites a pending Player relationship evaluation.
        (new \Synth\Core\DbManager\Dao\RelationshipQueueDao(\Synth\Bootstrap::db()))->queueEvaluation(intval($npcId), $jsonData, (bool) $hasPlayerAction);

        Logger::info("[REL-ASYNC] Queued evaluation for {$npcName} (NPC {$npcId})" .
                  ($listenerNpcId ? " + NPC-to-NPC with {$listenerName}" : ""));
        return true;

    } catch (Exception $e) {
        Logger::error("[REL-ASYNC] Failed to queue: " . $e->getMessage());
        return false;
    }
}

/**
 * Process all pending evaluations in the queue
 * Called at the start of each request (from context.php)
 *
 * @param int $limit Max number of evaluations to process (default 5)
 * @return array Results of processing
 */
function _relProcessQueue($limit = 5) {
    if (!\Synth\Bootstrap::has('db') || !\Synth\Bootstrap::db()) {
        return ['processed' => 0, 'error' => 'no database'];
    }

    $results = ['processed' => 0, 'errors' => [], 'retried' => 0, 'abandoned' => 0];

    try {
        // Get pending evaluations (oldest first, prioritize items with fewer retries)
        $rows = (new \Synth\Core\DbManager\Dao\RelationshipQueueDao(\Synth\Bootstrap::db()))->pendingEvaluations($limit);

        if (empty($rows)) {
            return $results;
        }

        require_once __DIR__.'/relationship_llm.php';
        $relLLM = new RelationshipLLM();

        if (!$relLLM->isAvailable()) {
            Logger::warn("[REL-ASYNC] LLM not available, skipping queue processing");
            return ['processed' => 0, 'error' => 'LLM not available'];
        }

        $successIds = [];      // Fully processed - delete
        $retryIds = [];        // Failed but will retry - increment retry_count
        $abandonIds = [];      // Exceeded max retries - delete with warning

        // Track which NPCs we've already lazy-initialized this session
        static $lazyInitChecked = [];

        foreach ($rows as $row) {
            $data = json_decode($row['eval_data'], true);
            $retryCount = intval($row['retry_count']);

            if (!$data) {
                $successIds[] = $row['id']; // Invalid data, just delete
                continue;
            }

            try {
                // Lazy init for speaker NPC if not already done
                if (!isset($lazyInitChecked[$data['npc_id']])) {
                    $initResult = $relLLM->analyzeNpc($data['npc_id'], false);
                    if (!empty($initResult['ok']) && empty($initResult['skipped'])) {
                        Logger::info("[REL-ASYNC] Lazy-initialized {$data['npc_name']}");
                    }
                    $lazyInitChecked[$data['npc_id']] = true;
                }

                // Lazy init for listener NPC if applicable
                if (!empty($data['listener_npc_id']) && !isset($lazyInitChecked[$data['listener_npc_id']])) {
                    $initResult = $relLLM->analyzeNpc($data['listener_npc_id'], false);
                    if (!empty($initResult['ok']) && empty($initResult['skipped'])) {
                        Logger::info("[REL-ASYNC] Lazy-initialized {$data['listener_name']}");
                    }
                    $lazyInitChecked[$data['listener_npc_id']] = true;
                }

                // Check if this is NPC-to-NPC conversation
                $isNpcToNpc = !empty($data['is_npc2npc']) || !empty($data['listener_npc_id']);

                // Check if Player was involved in this conversation
                // Player is involved if:
                // 1. Player explicitly said/did something (player_action set), OR
                // 2. NPC was talking TO the Player (not NPC-to-NPC)
                // This ensures NPCs form opinions about the Player even for NPC-initiated greetings
                $playerInvolved = !empty($data['context']['player_action']) || !$isNpcToNpc;

                // Only evaluate NPC->Player if Player was involved in the conversation
                if ($playerInvolved && !$isNpcToNpc) {
                    $evalResult = $relLLM->evaluateContext(
                        $data['npc_id'],
                        $data['dialogue'],
                        $data['context']
                    );

                    if ($evalResult['ok'] && !empty($evalResult['changes'])) {
                        Logger::info("[REL-ASYNC] Processed {$data['npc_name']}: " .
                                  count($evalResult['changes']) . " changes");
                    }
                } else if ($isNpcToNpc) {
                    Logger::debug("[REL-ASYNC] Skipping Player eval for NPC-to-NPC: {$data['npc_name']} -> {$data['listener_name']}");
                }

                // NPC-to-NPC evaluation
                if ($isNpcToNpc) {
                    $npcToNpcResult = $relLLM->evaluateNpcToNpcContext(
                        $data['npc_id'],
                        $data['listener_npc_id'],
                        $data['dialogue'],
                        $data['context']
                    );

                    if ($npcToNpcResult['ok']) {
                        $changes = count($npcToNpcResult['speaker']['changes'] ?? []) +
                                   count($npcToNpcResult['listener']['changes'] ?? []);
                        if ($changes > 0) {
                            Logger::info("[REL-ASYNC] NPC-to-NPC {$data['npc_name']} <-> {$data['listener_name']}: {$changes} changes");
                        }
                    }
                }

                // Success! Delete from queue
                $successIds[] = $row['id'];
                $results['processed']++;

            } catch (Exception $e) {
                $errorMsg = $e->getMessage();
                $results['errors'][] = "NPC {$data['npc_id']}: " . $errorMsg;

                // RETRY LOGIC: Don't delete on first error!
                // Only delete after REL_QUEUE_MAX_RETRIES attempts
                $maxRetries = defined('REL_QUEUE_MAX_RETRIES') ? REL_QUEUE_MAX_RETRIES : 3;

                if ($retryCount >= $maxRetries) {
                    // Exceeded max retries - log critical event and abandon
                    Logger::error("[REL-ASYNC] ABANDONED after {$retryCount} retries: NPC {$data['npc_name']} - {$errorMsg}");
                    $abandonIds[] = $row['id'];
                    $results['abandoned']++;
                } else {
                    // Increment retry count for next attempt
                    $retryIds[] = ['id' => $row['id'], 'error' => substr($errorMsg, 0, 500)];
                    $results['retried']++;
                    Logger::warn("[REL-ASYNC] Retry {$retryCount}/" . $maxRetries . " for NPC {$data['npc_name']}: {$errorMsg}");
                }
            }
        }

        // Delete successfully processed entries
        if (!empty($successIds)) {
            (new \Synth\Core\DbManager\Dao\RelationshipQueueDao(\Synth\Bootstrap::db()))->deleteEvaluations($successIds);
        }

        // Delete abandoned entries (exceeded max retries)
        if (!empty($abandonIds)) {
            (new \Synth\Core\DbManager\Dao\RelationshipQueueDao(\Synth\Bootstrap::db()))->deleteEvaluations($abandonIds);
        }

        // Increment retry count for failed entries (will try again later)
        foreach ($retryIds as $retry) {
            (new \Synth\Core\DbManager\Dao\RelationshipQueueDao(\Synth\Bootstrap::db()))->retryEvaluation(intval($retry['id']), $retry['error']);
        }

    } catch (Exception $e) {
        Logger::error("[REL-ASYNC] Queue processing error: " . $e->getMessage());
    }

    return $results;
}
// Maximum retries before deleting a failed queue item
define('REL_QUEUE_MAX_RETRIES', 3);

/**
 * Get queue status (for debugging)
 */
function _relGetQueueStatus() {
    try {
        $count = (new \Synth\Core\DbManager\Dao\RelationshipQueueDao(\Synth\Bootstrap::db()))->evaluationCount();
        return ['pending' => intval($count['cnt'] ?? 0)];
    } catch (Exception $e) {
        return ['pending' => 0, 'error' => $e->getMessage()];
    }
}

/**
 * Queue an NPC for relationship initialization (TEXT->JSONB parsing)
     * Called from profile import/update paths to avoid blocking map load
 *
 * @param int $npcId The NPC ID
 * @param string $npcName The NPC name
 */
function _relQueueNpcInit($npcId, $npcName) {
    if (!\Synth\Bootstrap::has('db') || !\Synth\Bootstrap::db()) {
        return false;
    }

    $queueData = [
        'npc_id' => $npcId,
        'npc_name' => $npcName,
        'type' => 'init',  // Mark as init-only (no conversation to evaluate)
        'queued_at' => date('Y-m-d H:i:s')
    ];

    $jsonData = json_encode($queueData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    try {
        // relationship_init_queue holds init requests (separate from the eval queue); the first request wins.
        (new \Synth\Core\DbManager\Dao\RelationshipQueueDao(\Synth\Bootstrap::db()))->queueInitialization(intval($npcId), $jsonData);

        return true;

    } catch (Exception $e) {
        Logger::error("[REL-ASYNC] Failed to queue initialization: " . $e->getMessage());
        return false;
    }
}

/**
 * Process pending NPC inits from queue
 * Called at the start of each request (from context.php)
 *
 * @param int $limit Max number to process per request
 */
function _relProcessInitQueue($limit = 5) {
    if (!\Synth\Bootstrap::has('db') || !\Synth\Bootstrap::db()) {
        return ['processed' => 0];
    }

    $results = ['processed' => 0, 'retried' => 0, 'abandoned' => 0];

    try {
        $rows = (new \Synth\Core\DbManager\Dao\RelationshipQueueDao(\Synth\Bootstrap::db()))->pendingInitializations($limit);

        if (empty($rows)) {
            return $results;
        }

        require_once __DIR__.'/relationship_llm.php';
        $relLLM = new RelationshipLLM();

        if (!$relLLM->isAvailable()) {
            return ['processed' => 0, 'error' => 'LLM not available'];
        }

        $successIds = [];
        $retryIds = [];
        $abandonIds = [];

        foreach ($rows as $row) {
            $data = json_decode($row['init_data'], true);
            $retryCount = intval($row['retry_count']);

            if (!$data) {
                $successIds[] = $row['id'];
                continue;
            }

            try {
                // Analyze available relationship source data into JSONB.
                $initResult = $relLLM->analyzeNpc($data['npc_id'], false);
                if (!empty($initResult['ok']) && empty($initResult['skipped'])) {
                    Logger::info("[REL-ASYNC] Initialized relationships for {$data['npc_name']}");
                }
                $successIds[] = $row['id'];
                $results['processed']++;
            } catch (Exception $e) {
                $errorMsg = $e->getMessage();
                $maxRetries = defined('REL_QUEUE_MAX_RETRIES') ? REL_QUEUE_MAX_RETRIES : 3;

                if ($retryCount >= $maxRetries) {
                    Logger::error("[REL-ASYNC] ABANDONED init after {$retryCount} retries: {$data['npc_name']} - {$errorMsg}");
                    $abandonIds[] = $row['id'];
                    $results['abandoned']++;
                } else {
                    $retryIds[] = ['id' => $row['id'], 'error' => substr($errorMsg, 0, 500)];
                    $results['retried']++;
                    Logger::warn("[REL-ASYNC] Init retry {$retryCount}/" . $maxRetries . " for {$data['npc_name']}: {$errorMsg}");
                }
            }
        }

        if (!empty($successIds)) {
            (new \Synth\Core\DbManager\Dao\RelationshipQueueDao(\Synth\Bootstrap::db()))->deleteInitializations($successIds);
        }

        if (!empty($abandonIds)) {
            (new \Synth\Core\DbManager\Dao\RelationshipQueueDao(\Synth\Bootstrap::db()))->deleteInitializations($abandonIds);
        }

        foreach ($retryIds as $retry) {
            (new \Synth\Core\DbManager\Dao\RelationshipQueueDao(\Synth\Bootstrap::db()))->retryInitialization(intval($retry['id']), $retry['error']);
        }

    } catch (Exception $e) {
        Logger::error("[REL-ASYNC] Init queue error: " . $e->getMessage());
    }

    return $results;
}
