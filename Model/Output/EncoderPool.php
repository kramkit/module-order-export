<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model\Output;

/** Bounded, ordered fan-out. A slow earlier frame cannot reorder a later part. */
final class EncoderPool
{
    private array $pending = [];
    private array $idle = [];

    public function __construct(private string $kind, private int $limit)
    {
        if ($limit < 1 || $limit > 4 || !in_array($kind, ['fragment', 'twig', 'xslt'], true)) {
            throw new \InvalidArgumentException('Invalid export pool configuration.');
        }
    }

    public function submit(string $packet, \Closure $receive): void
    {
        if (count($this->pending) === $this->limit) {
            $this->receive();
        }
        if (!$this->pending && !$this->idle && $this->kind === 'fragment') {
            // Start the interpreters together before the first large input could block a pipe.
            for ($n = 0; $n < $this->limit; ++$n) {
                $this->idle[] = new EncoderProcess($this->kind);
            }
        }
        $worker = array_pop($this->idle) ?? new EncoderProcess($this->kind);
        try {
            $worker->send($packet);
            $this->pending[] = [$worker, $receive];
        } catch (\Throwable $e) {
            $worker->close();
            throw $e;
        }
    }

    private function receive(): void
    {
        [$worker, $callback] = array_shift($this->pending);
        try {
            $callback($worker);
            if ($this->kind === 'fragment') {
                $this->idle[] = $worker;
                return;
            }
        } catch (\Throwable $e) {
            $worker->close();
            throw $e;
        }
        // Each merchant template starts with a fresh engine and resource budget.
        $worker->close();
    }

    public function finish(): void
    {
        while ($this->pending) {
            $this->receive();
        }
    }

    public function close(): void
    {
        foreach ($this->pending as [$worker]) {
            $worker->close();
        }
        foreach ($this->idle as $worker) {
            $worker->close();
        }
        $this->pending = $this->idle = [];
    }
}
