<?php

declare(strict_types=1);

namespace Synth\Managers\Diary;

use Synth\Bootstrap;

// The v2 diary_request event: admits one diary generation job and answers with the admission stream it returns.
// Reached from api/v2 PipelineRouter.
final class DiaryRequestEvent
{
    public static function admit($db): void
    {
        require_once dirname(__DIR__, 2).'/workers/Memory/Native/synth_diary_jobs.php';
        try {
            $body = synth_diary_admit_request($db);
            header('Content-Type: application/x-ndjson; charset=utf-8');
            header('Cache-Control: no-store');
            Bootstrap::set('SYNTH_PROTOCOL_RESPONSE_BODY', $body);
            echo $body;
        } catch (\SYNTHProtocolCancelled $error) { throw $error; }
        catch (\Throwable $error) {
            \Logger::warn('Native diary admission rejected; no generation was queued.');
            synth_protocol_emit_terminal_error('diary_rejected', 'Diary admission failed; no generation was queued.');
        }
    }

    /** Returns the canonical diary request reason for manual, sleep, or wait admission. */
    public static function normalizeReason(string $reason): string
    {
        $clean = strtolower(trim($reason));
        return in_array($clean, ['manual', 'sleep', 'wait'], true) ? $clean : 'manual';
    }
}
