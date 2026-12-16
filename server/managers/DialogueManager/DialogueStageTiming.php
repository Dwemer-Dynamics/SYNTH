<?php

// Records elapsed milliseconds for one claimed dialogue request, including any backup attempts.
declare(strict_types=1);

namespace Synth\Managers\DialogueManager;

use Synth\Lib\Logger;

final class DialogueStageTiming
{
    private readonly int $startNs;
    private readonly float $bootstrapMs;
    /** @var array<string, float> */
    private array $stages = [];

    // Include HTTP bootstrap and routing, then use a monotonic clock for the rest of the turn.
    public function __construct()
    {
        $this->startNs = hrtime(true);
        $now = microtime(true);
        $start = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
        $this->bootstrapMs = is_float($start) && $start <= $now ? ($now - $start) * 1000 : 0.0;
        $this->mark('received');
    }

    // A backup connector or another line must never replace an earlier milestone.
    public function mark(string $stage): void
    {
        $this->stages[$stage] ??= round($this->bootstrapMs + (hrtime(true) - $this->startNs) / 1_000_000, 1);
    }

    // The pipeline exits directly on shortcuts, refusals and normal completion. Register only after
    // the claim to exclude replays and retain just the clock and wire ID until shutdown.
    public static function startPipeline(string $requestId): void
    {
        $timing = TurnState::current()->timing = new self();
        $timing->mark('claimed');
        register_shutdown_function([$timing, 'emit'], $requestId);
    }

    // A direct reply can bypass model chunking. Keep player transcripts separate from the first NPC.
    public function buffered(string $role): void
    {
        if ($role === 'player') $this->mark('player_speech');
        if ($role === 'npc') $this->mark('line1_buffered');
    }

    // Use the role frozen when the line was queued. Buffered output can run after a voice switch.
    public function published(string $role, ?string $speechStatus): void
    {
        if ($role === 'player') {
            $this->mark('player_published');
        } elseif ($role === 'narrator') {
            $this->mark('narrator_published');
        } elseif ($role === 'npc' && !isset($this->stages['line1_published'])) {
            $this->mark(match ($speechStatus) {
                'ready' => 'line1_tts_ready',
                'pending' => 'line1_tts_pending',
                'failed' => 'line1_tts_failed',
                default => 'line1_text_only',
            });
            $this->mark('line1_published');
        }
    }

    // Observe the terminal wire status without changing the response or its durable owner.
    public function terminal(string $status): void
    {
        $this->mark(match ($status) {
            'complete' => 'reply_completed',
            'cancelled' => 'cancelled',
            default => 'reply_failed',
        });
    }

    // Only the wire identifier, manager outcome and fixed stage names reach the log.
    // Logging errors must leave the original return or cancellation intact.
    public function emit(string $requestId): void
    {
        try {
            $this->mark('end');
            Logger::log(Logger::INFO, 'DialogueTiming', [
                'request_id' => \synth_protocol_valid_id($requestId) ? $requestId : null,
                'outcome' => match (true) {
                    isset($this->stages['reply_completed']) => 'completed',
                    isset($this->stages['cancelled']) => 'cancelled',
                    isset($this->stages['acknowledged']) => 'acknowledged',
                    isset($this->stages['rejected']) => 'rejected',
                    default => 'not_completed',
                },
                'stages_ms' => $this->stages,
            ]);
        } catch (\Throwable) {
            // Best effort only.
        }
    }
}
