<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model\Delivery;

final class CloudResponse
{
    public function __construct(
        public readonly int $status,
        public readonly array $headers = [],
        private readonly string $body = ''
    ) {
    }

    public function successful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    public function uncertain(): bool
    {
        return $this->status === 0 || ($this->status >= 500 && $this->status < 600);
    }

    public function json(): array
    {
        $data = json_decode($this->body, true, 32);
        return is_array($data) ? $data : [];
    }
}
