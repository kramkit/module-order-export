<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model\Delivery;

final class Dropbox
{
    private const API = 'https://api.dropboxapi.com/2/files/';
    private const UPLOAD = 'https://content.dropboxapi.com/2/files/';
    private const MAX_SIZE = 2199019061248;

    private readonly CloudOAuth $http;
    private readonly string $directory;

    public function __construct(CloudTransport $transport, array $config)
    {
        $directory = $config['directory'] ?? null;
        if (
            !is_string($directory) || strlen($directory) > 1024 || !str_starts_with($directory, '/')
            || !preg_match('//u', $directory) || preg_match('/[\x00-\x1f\x7f:\\\\]/', $directory)
            || preg_match('~//|/\.{1,2}(?:/|\z)~D', $directory) || ($directory !== '/' && str_ends_with($directory, '/'))
        ) {
            throw new \RuntimeException();
        }
        $this->directory = rtrim($directory, '/');
        $this->http = new CloudOAuth($transport, CloudOAuth::DROPBOX, $config);
    }

    public function send(CloudArtifact $file, string $name): void
    {
        if ($file->size > self::MAX_SIZE) {
            throw new \RuntimeException();
        }
        $path = $this->directory . '/' . $name;
        $hash = $file->dropboxHash();
        if ($this->received($path, $file->size, $hash)) {
            return;
        }
        $commit = ['path' => $path, 'mode' => 'add', 'autorename' => false, 'strict_conflict' => true];
        $response = $file->size <= CloudArtifact::CHUNK_SIZE
            ? $this->content('upload', $commit + ['content_hash' => $hash], $file->chunk(0))
            : $this->uploadSession($file, $commit);
        if ($response->successful()) {
            $this->verify($response->json(), $path, $file->size, $hash);
            return;
        }
        if ((!$response->uncertain() && $response->status !== 409) || !$this->received($path, $file->size, $hash)) {
            throw new \RuntimeException();
        }
    }

    /** @phpstan-impure The remote file may change between calls. */
    private function received(string $path, int $size, string $hash): bool
    {
        $response = $this->http->request(
            'POST',
            self::API . 'get_metadata',
            ['Content-Type: application/json'],
            json_encode(['path' => $path], JSON_THROW_ON_ERROR)
        );
        $data = $response->json();
        $error = $data['error'] ?? null;
        if ($response->status === 409 && ($error['.tag'] ?? null) === 'path' && ($error['path']['.tag'] ?? null) === 'not_found') {
            return false;
        }
        if (!$response->successful() || ($data['.tag'] ?? null) !== 'file') {
            throw new \RuntimeException();
        }
        $this->verify($data, $path, $size, $hash);
        return true;
    }

    private function verify(array $data, string $path, int $size, string $hash): void
    {
        $remote = $data['content_hash'] ?? null;
        if (
            ($data['path_lower'] ?? null) !== mb_strtolower($path, 'UTF-8') || ($data['size'] ?? null) !== $size
            || !is_string($remote) || !hash_equals($hash, $remote)
        ) {
            throw new \RuntimeException();
        }
    }

    private function uploadSession(CloudArtifact $file, array $commit): CloudResponse
    {
        $started = $this->content('upload_session/start', ['close' => false]);
        $session = $started->json()['session_id'] ?? null;
        if (!$started->successful() || !is_string($session) || !preg_match('/\A[\x21-\x7e]{1,512}\z/D', $session)) {
            throw new \RuntimeException();
        }
        for ($offset = 0; $offset < $file->size; $offset += CloudArtifact::CHUNK_SIZE) {
            $chunk = $file->chunk($offset);
            $args = [
                'cursor' => ['session_id' => $session, 'offset' => $offset],
                'close' => false,
                'content_hash' => hash('sha256', hash('sha256', $chunk, true)),
            ];
            $result = $this->content('upload_session/append_v2', $args, $chunk);
            if ($result->uncertain()) {
                // Appending again at the same offset must either succeed or report its current offset.
                $result = $this->content('upload_session/append_v2', $args, $chunk);
            }
            $error = $result->json()['error'] ?? null;
            if (
                !$result->successful() && !(
                    $result->status === 409 && ($error['.tag'] ?? null) === 'incorrect_offset'
                && ($error['correct_offset'] ?? null) === $offset + strlen($chunk)
                )
            ) {
                throw new \RuntimeException();
            }
        }
        return $this->content('upload_session/finish', [
            'cursor' => ['session_id' => $session, 'offset' => $file->size],
            'commit' => $commit,
        ]);
    }

    private function content(string $endpoint, array $args, string $body = ''): CloudResponse
    {
        return $this->http->request('POST', self::UPLOAD . $endpoint, [
            'Content-Type: application/octet-stream', 'Dropbox-API-Arg: ' . json_encode($args, JSON_THROW_ON_ERROR),
        ], $body);
    }
}
