<?php

// How long one provider attempt may stay silent before its caller moves to a backup model.
declare(strict_types=1);

namespace Synth\Drivers\Llm;

final class FirstTextDeadline
{
    private static ?self $next = null;
    private int $endsAt = 0;
    private bool $met = false;

    private function __construct(private readonly int $seconds) {}

    // The next provider stream takes this deadline. Zero seconds never expires.
    public static function arm(int $seconds): self
    {
        $deadline = new self($seconds);
        self::$next = $seconds > 0 ? $deadline : null;
        return $deadline;
    }

    public static function take(): ?self
    {
        $deadline = self::$next;
        self::$next = null;
        return $deadline;
    }

    // Text arrived, or the attempt ended. Later streams must not inherit an unused deadline.
    public function release(): void
    {
        $this->met = true;
        if (self::$next === $this) {
            self::$next = null;
        }
    }

    // The first check starts the clock, so waiting for a shared model slot does not count.
    public function expired(): bool
    {
        if ($this->met) {
            return false;
        }
        $now = hrtime(true);
        $this->endsAt = $this->endsAt ?: $now + $this->seconds * 1_000_000_000;
        return $now >= $this->endsAt;
    }
}
