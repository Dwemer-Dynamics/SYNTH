<?php

declare(strict_types=1);

namespace Synth\Managers\MemoryManager\MiniMe;

/**
 * RAII wrapper around an in-flight non-blocking curl_multi MiniMe prefetch handle bundle.
 * Automatically aborts and releases all curl handles on __destruct() so early exits,
 * terminate(), or SYNTHProtocolCancelled never leak sockets or multi handles.
 */
final class MiniMePrefetch
{
    private bool $closed = false;

    /**
     * @param array<string, \CurlHandle> $handles
     * @param \ArrayObject<string, string> $bodies
     * @param array<string, int> $startedAt
     * @param list<string> $paths
     */
    public function __construct(
        private ?\CurlMultiHandle $multi,
        private array $handles,
        public readonly \ArrayObject $bodies,
        public readonly array $startedAt,
        public readonly array $paths,
        public readonly string $text,
        public readonly bool $classify,
        private readonly ?\Closure $onClose = null,
    ) {
    }

    public function __destruct()
    {
        $this->close();
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function multiHandle(): ?\CurlMultiHandle
    {
        return $this->multi;
    }

    /** @return array<string, \CurlHandle> */
    public function handles(): array
    {
        return $this->handles;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $multi = $this->multi;
        $handles = $this->handles;
        $this->multi = null;
        $this->handles = [];
        if ($multi instanceof \CurlMultiHandle) {
            foreach ($handles as $handle) {
                if ($handle instanceof \CurlHandle) {
                    @curl_multi_remove_handle($multi, $handle);
                }
            }
            @curl_multi_close($multi);
        }
        if ($this->onClose !== null) {
            ($this->onClose)();
        }
    }
}
