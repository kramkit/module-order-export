<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model\Delivery;

final class CloudArtifact
{
    public const CHUNK_SIZE = 4194304;

    private $stream;
    public readonly int $size;

    public function __construct(public readonly string $path)
    {
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new \RuntimeException();
        }
        $stat = fstat($stream);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || $stat['size'] < 0) {
            fclose($stream);
            throw new \RuntimeException();
        }
        $this->stream = $stream;
        $this->size = $stat['size'];
    }

    public function __destruct()
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
    }

    public function chunk(int $offset): string
    {
        $length = min(self::CHUNK_SIZE, $this->size - $offset);
        if ($length === 0) {
            return '';
        }
        if ($length < 0 || fseek($this->stream, $offset) !== 0) {
            throw new \RuntimeException();
        }
        $content = stream_get_contents($this->stream, $length);
        if ($content === false || strlen($content) !== $length) {
            throw new \RuntimeException();
        }
        return $content;
    }

    public function hash(string $algorithm): string
    {
        if (!rewind($this->stream)) {
            throw new \RuntimeException();
        }
        $context = hash_init($algorithm);
        if (hash_update_stream($context, $this->stream) !== $this->size) {
            throw new \RuntimeException();
        }
        return hash_final($context);
    }

    public function dropboxHash(): string
    {
        $hash = hash_init('sha256');
        for ($offset = 0; $offset < $this->size; $offset += self::CHUNK_SIZE) {
            hash_update($hash, hash('sha256', $this->chunk($offset), true));
        }
        return hash_final($hash);
    }
}
