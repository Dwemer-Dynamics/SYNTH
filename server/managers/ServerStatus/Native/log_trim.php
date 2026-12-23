<?php

require_once(dirname(__DIR__, 3).'/lib/legacy_logger.php');

/**
 * Initialize log trimming once per server restart (deferred after DB ready)
 * Keeps last $maxLines lines for known log files when AUTO_TRIM_LOGS_ENABLED is true
 */
function initializeLogTrimming($maxLines = 10000) {
    try {
        if (!\Synth\Bootstrap::has('db') || !is_object(\Synth\Bootstrap::db())) {
            return;
        }

        $config = \Synth\Managers\ConfigManager\ConfigManager::shared();
        // Read enabled flag (default true)
        $enabledRow = ['value' => $config->get('meta', 'AUTO_TRIM_LOGS_ENABLED')];
        $enabled = true;
        if (is_array($enabledRow) && isset($enabledRow['value'])) {
            $enabled = in_array(strtolower(trim((string)$enabledRow['value'])), ['true','1','yes','on']);
        } else {
            // persist default true, insert-only: a row that appeared since the read (or a failed read) keeps its value
            $config->setDefault('meta', 'AUTO_TRIM_LOGS_ENABLED', 'true');
            $enabled = true;
        }

        if (!$enabled) {
            Logger::info("Log trimming disabled by setting");
            return;
        }

        // Prevent frequent runs within the same day (or at most every 30 minutes)
        $lastRunRow = ['value' => $config->get('meta', 'AUTO_TRIM_LOGS_LAST_RUN')];
        $now = time();
        if (is_array($lastRunRow) && isset($lastRunRow['value'])) {
            $lastRun = (int)$lastRunRow['value'];
            if ($now - $lastRun < 1800) { // 30 minutes
                Logger::info("Skipping log trimming (recently ran)");
                return;
            }
        }

        $logDir = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'log' . DIRECTORY_SEPARATOR;
        $logFiles = [
            'apache_error.log',
            'synth.log',
            'output_from_llm.log',
            'context_sent_to_llm.log',
            'context_sent_to_llm_fast.log',
            'output_to_plugin.log',
            'stt.log',
            'vision.log',
            'debugStream.log',
            'service.log',
            'monitor.log',
            'manager.log'
        ];

        $trimCount = 0;
        foreach ($logFiles as $file) {
            $path = $logDir . $file;
            if (is_file($path) && is_readable($path) && is_writable($path)) {
                trimFileToLastLines($path, $maxLines);
                $trimCount++;
            }
        }

        // The database half of the request logs: retention for the model and media logs (days and row cap are meta settings).
        try {
            $pruned = \Synth\Drivers\Llm\Logging\DatabaseLlmRequestRecorder::prune();
            Logger::info("LLM request log retention applied: " . json_encode($pruned));
        } catch (Throwable $e) {
            Logger::warn("LLM request log retention failed: " . get_class($e));
        }
        try {
            $pruned = \Synth\Drivers\Llm\Logging\MediaRequestRecorder::prune();
            Logger::info("Media request log retention applied: " . json_encode($pruned));
        } catch (Throwable $e) {
            Logger::warn("Media request log retention failed: " . get_class($e));
        }

        $config->set('meta', 'AUTO_TRIM_LOGS_LAST_RUN', (string)$now);
        Logger::info("Log trimming run completed for $trimCount files");
    } catch (Throwable $e) {
        Logger::warn("Error during log trimming: ".$e->getMessage());
    }
}

/**
 * Tail a file and rewrite only the last $maxLines lines
 */
function trimFileToLastLines($filePath, $maxLines) {
    $fp = @fopen($filePath, 'r');
    if (!$fp) return;
    $buffer = 8192;
    $lines = [];
    $chunk = '';
    fseek($fp, 0, SEEK_END);
    $pos = ftell($fp);
    while ($pos > 0 && count($lines) <= $maxLines) {
        $read = ($pos >= $buffer) ? $buffer : $pos;
        $pos -= $read;
        fseek($fp, $pos);
        $chunk = fread($fp, $read) . $chunk;
        while (($nl = strrpos($chunk, "\n")) !== false) {
            $line = substr($chunk, $nl + 1);
            $chunk = substr($chunk, 0, $nl);
            array_unshift($lines, $line);
            if (count($lines) > $maxLines) break 2;
        }
    }
    if ($chunk !== '' && count($lines) < $maxLines) {
        array_unshift($lines, $chunk);
    }
    fclose($fp);

    $tmp = $filePath . '.tmp';
    $out = @fopen($tmp, 'w');
    if (!$out) return;
    $start = max(0, count($lines) - $maxLines);
    for ($i=$start; $i<count($lines); $i++) {
        $l = rtrim($lines[$i], "\r\n");
        fwrite($out, $l . "\n");
    }
    fclose($out);
    @rename($tmp, $filePath);
    // Keep logs readable/writable for owner+group; use octal literal (not decimal).
    @chmod($filePath, 0664);
}

/**
 * Deferred init similar to automatic backups
 */
function deferredLogTrimInit() {
    static $hasRun = false;
    if ($hasRun) return;
    $hasRun = true;
    initializeLogTrimming(10000);
}

?>


