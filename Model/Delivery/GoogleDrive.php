<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model\Delivery;

final class GoogleDrive
{
    private const API = 'https://www.googleapis.com/drive/v3/files';
    private const UPLOAD = 'https://www.googleapis.com/upload/drive/v3/files';
    private const FIELDS = 'id,name,parents,trashed,size,sha256Checksum,md5Checksum';
    private const MAX_SIZE = 5497558138880;

    private readonly CloudOAuth $http;
    private readonly string $folder;
    private readonly ?string $sharedDrive;

    public function __construct(CloudTransport $transport, array $config)
    {
        $this->folder = $this->id($config['folder_id'] ?? null);
        if ($this->folder === 'root') {
            throw new \RuntimeException();
        }
        $this->sharedDrive = isset($config['shared_drive_id']) ? $this->id($config['shared_drive_id']) : null;
        $this->http = new CloudOAuth($transport, CloudOAuth::GOOGLE, $config);
    }

    public function send(CloudArtifact $file, string $name): void
    {
        if ($file->size > self::MAX_SIZE) {
            throw new \RuntimeException();
        }
        $path = $file->path . '.drive-reservation';
        $identity = ['folder' => $this->folder, 'name' => $name, 'sha256' => $file->hash('sha256')];
        if (is_link($path)) {
            throw new \RuntimeException();
        }
        if (file_exists($path)) {
            $id = $this->reservedId($path, $identity);
            if ($this->received($id, $file, $identity)) {
                return;
            }
        } else {
            // Drive permits duplicate names. A saved provider-issued ID makes retries create-only
            // even if the previous create succeeded and its response was lost.
            $this->checkName($name);
            $result = $this->http->request('GET', self::API . '/generateIds?count=1&space=drive&type=files');
            if (!$result->successful()) {
                throw new \RuntimeException();
            }
            $id = $this->id($result->json()['ids'][0] ?? null);
            $identity['id'] = $id;
            $this->reserve($path, $identity);
        }
        $this->syncDirectory(dirname($path));
        $this->upload($id, $file, $name);
        if (!$this->received($id, $file, $identity)) {
            throw new \RuntimeException();
        }
    }

    private function checkName(string $name): void
    {
        $query = [
            'q' => "'{$this->folder}' in parents and name = '{$name}' and trashed = false",
            'fields' => 'files(id),incompleteSearch,nextPageToken',
            'pageSize' => 2,
            'supportsAllDrives' => 'true',
            'includeItemsFromAllDrives' => 'true',
        ];
        if ($this->sharedDrive !== null) {
            $query['corpora'] = 'drive';
            $query['driveId'] = $this->sharedDrive;
        }
        $response = $this->http->request('GET', self::API . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        $data = $response->json();
        if (
            !$response->successful() || ($data['files'] ?? null) !== []
            || ($data['incompleteSearch'] ?? false) !== false || !empty($data['nextPageToken'])
        ) {
            throw new \RuntimeException();
        }
    }

    private function reservedId(string $path, array $identity): string
    {
        $contents = is_file($path) ? @file_get_contents($path, false, null, 0, 2048) : false;
        $data = is_string($contents) ? json_decode($contents, true, 8) : null;
        $id = $this->id($data['id'] ?? null);
        $identity['id'] = $id;
        if ($data !== $identity) {
            throw new \RuntimeException();
        }
        return $id;
    }

    private function reserve(string $path, array $identity): void
    {
        $contents = json_encode($identity, JSON_THROW_ON_ERROR);
        // Exclusive creation avoids replacing another worker's reservation. Fail closed if
        // a stopped worker leaves an incomplete reservation.
        $stream = @fopen($path, 'xb');
        if ($stream === false) {
            throw new \RuntimeException();
        }
        try {
            if (
                !@chmod($path, 0600) || @fwrite($stream, $contents) !== strlen($contents)
                || !@fflush($stream) || !@fsync($stream)
            ) {
                throw new \RuntimeException();
            }
        } finally {
            fclose($stream);
        }
    }

    private function syncDirectory(string $path): void
    {
        $directory = @fopen($path, 'rb');
        if ($directory === false) {
            throw new \RuntimeException();
        }
        try {
            if (!@fsync($directory)) {
                throw new \RuntimeException();
            }
        } finally {
            fclose($directory);
        }
    }

    /** @phpstan-impure The remote file may change between calls. */
    private function received(string $id, CloudArtifact $file, array $identity): bool
    {
        $response = $this->http->request('GET', self::API . '/' . rawurlencode($id)
            . '?supportsAllDrives=true&fields=' . rawurlencode(self::FIELDS));
        if ($response->status === 404) {
            return false;
        }
        $data = $response->json();
        if (
            !$response->successful() || ($data['id'] ?? null) !== $id || ($data['name'] ?? null) !== $identity['name']
            || ($data['parents'] ?? null) !== [$this->folder] || ($data['trashed'] ?? null) !== false
            || ($data['size'] ?? null) !== (string)$file->size
        ) {
            throw new \RuntimeException();
        }
        $remote = $data['sha256Checksum'] ?? null;
        if (is_string($remote) && hash_equals($identity['sha256'], $remote)) {
            return true;
        }
        $md5 = $data['md5Checksum'] ?? null;
        if ($remote === null && is_string($md5) && hash_equals($file->hash('md5'), $md5)) {
            return true;
        }
        throw new \RuntimeException();
    }

    private function upload(string $id, CloudArtifact $file, string $name): void
    {
        $metadata = json_encode(['id' => $id, 'name' => $name, 'parents' => [$this->folder],
            'mimeType' => 'application/octet-stream'], JSON_THROW_ON_ERROR);
        if ($file->size === 0) {
            $boundary = 'kramkit-' . bin2hex(random_bytes(16));
            $this->http->request(
                'POST',
                self::UPLOAD . '?uploadType=multipart&supportsAllDrives=true',
                ['Content-Type: multipart/related; boundary=' . $boundary],
                "--{$boundary}\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n{$metadata}"
                . "\r\n--{$boundary}\r\nContent-Type: application/octet-stream\r\n\r\n\r\n--{$boundary}--\r\n"
            );
            return;
        }
        $response = $this->http->request(
            'POST',
            self::UPLOAD . '?uploadType=resumable&supportsAllDrives=true',
            ['Content-Type: application/json; charset=UTF-8', 'X-Upload-Content-Type: application/octet-stream',
                'X-Upload-Content-Length: ' . $file->size],
            $metadata
        );
        if (!$response->successful()) {
            return;
        }
        $session = $response->headers['location'] ?? '';
        if (
            !preg_match('~\Ahttps://www\.googleapis\.com/upload/drive/v3/files\?[\x21-\x7e]+\z~D', $session)
            || str_contains($session, '#') || str_contains($session, '\\')
            || !preg_match('/[?&]upload_id=[A-Za-z0-9_-]+(?:&|\z)/D', $session)
        ) {
            throw new \RuntimeException();
        }
        $this->uploadChunks($file, $session);
    }

    private function uploadChunks(CloudArtifact $file, string $session): void
    {
        $offset = 0;
        $stalls = 0;
        while ($offset < $file->size) {
            $chunk = $file->chunk($offset);
            $end = $offset + strlen($chunk) - 1;
            $response = $this->http->request('PUT', $session, ['Content-Type: application/octet-stream',
                "Content-Range: bytes {$offset}-{$end}/{$file->size}"], $chunk);
            if ($response->uncertain()) {
                $response = $this->http->request('PUT', $session, ["Content-Range: bytes */{$file->size}"]);
            }
            if ($response->status !== 308) {
                return;
            }
            $range = $response->headers['range'] ?? null;
            if ($range !== null && !preg_match('/\Abytes=0-([0-9]{1,14})\z/D', $range, $matches)) {
                throw new \RuntimeException();
            }
            $next = $range === null ? 0 : (int)$matches[1] + 1;
            if ($next < $offset || $next > $end + 1 || $next >= $file->size) {
                throw new \RuntimeException();
            }
            $stalls = $next === $offset ? $stalls + 1 : 0;
            if ($stalls >= 3) {
                return;
            }
            $offset = $next;
        }
    }

    private function id(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/\A[A-Za-z0-9_-]{1,200}\z/D', $value)) {
            throw new \RuntimeException();
        }
        return $value;
    }
}
