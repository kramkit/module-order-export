<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model\Delivery;

use Aws\S3\S3Client;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Mail\Address;
use Magento\Framework\Mail\EmailMessageInterfaceFactory;
use Magento\Framework\Mail\MimeMessageInterfaceFactory;
use Magento\Framework\Mail\MimePartInterfaceFactory;
use Magento\Framework\Mail\TransportInterfaceFactory;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\MixedPart;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SFTP;

final class Destinations
{
    public function __construct(
        private readonly DeploymentConfig $deploymentConfig,
        private readonly MimePartInterfaceFactory $mimeParts,
        private readonly MimeMessageInterfaceFactory $mimeMessages,
        private readonly EmailMessageInterfaceFactory $messages,
        private readonly TransportInterfaceFactory $transports,
        private readonly ?CloudTransport $cloudTransport = null
    ) {
    }

    public function options(): array
    {
        $options = ['local' => 'Private archive'];
        foreach ($this->connections() as $alias => $config) {
            if (
                is_string($alias) && preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/D', $alias)
                && $alias !== 'local' && is_array($config) && isset($config['label'], $config['type'])
                && is_string($config['label']) && $config['label'] !== ''
                && in_array($config['type'], ['https', 'sftp', 's3', 'email', 'google_drive', 'dropbox'], true)
            ) {
                $options[$alias] = $config['label'];
            }
        }
        return $options;
    }

    public function send(string $alias, string $absoluteFile, string $downloadName, int $jobId): void
    {
        if ($alias === 'local') {
            return;
        }
        try {
            $connections = $this->connections();
            if (
                !isset($this->options()[$alias], $connections[$alias]) || $jobId < 1
                || !str_starts_with($absoluteFile, '/') || is_link($absoluteFile) || !is_file($absoluteFile) || !is_readable($absoluteFile)
                || !preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._-]{0,199}\z/D', $downloadName)
                || $downloadName === '.' || $downloadName === '..'
            ) {
                throw new \RuntimeException();
            }
            $config = $connections[$alias];
            if ($config['type'] === 'https') {
                $this->https($config, $absoluteFile, $downloadName, $jobId);
            } elseif ($config['type'] === 'sftp') {
                $this->sftp($config, $absoluteFile, $downloadName);
            } elseif ($config['type'] === 's3') {
                $this->s3($config, $absoluteFile, $downloadName, $jobId);
            } elseif (in_array($config['type'], ['google_drive', 'dropbox'], true)) {
                $transport = $this->cloudTransport ?? new CloudTransport();
                $destination = $config['type'] === 'google_drive'
                    ? new GoogleDrive($transport, $config)
                    : new Dropbox($transport, $config);
                $destination->send(new CloudArtifact($absoluteFile), $jobId . '-' . $downloadName);
            } else {
                $this->email($config, $absoluteFile, $downloadName);
            }
        } catch (\Throwable $e) {
            // Never expose connection settings, credentials, or remote responses to callers.
            throw new \RuntimeException('Export delivery failed. Check the server configuration.');
        }
    }

    private function connections(): array
    {
        $value = $this->deploymentConfig->get('kramkit_order_export/destinations');
        return is_array($value) ? $value : [];
    }

    private function https(array $config, string $file, string $name, int $jobId): void
    {
        $url = $config['url'] ?? null;
        $parts = is_string($url) ? parse_url($url) : false;
        if (
            !is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
        ) {
            throw new \RuntimeException();
        }
        $size = filesize($file);
        $stream = fopen($file, 'rb');
        if ($size === false || $stream === false) {
            throw new \RuntimeException();
        }
        try {
            $headers = ['Content-Type: application/octet-stream', 'Content-Length: ' . $size,
                'Content-Disposition: attachment; filename="' . $name . '"',
                'Idempotency-Key: order-export-' . $jobId];
            if (isset($config['bearer_token'])) {
                if (!is_string($config['bearer_token']) || preg_match('/[\r\n]/', $config['bearer_token'])) {
                    throw new \RuntimeException();
                }
                $headers[] = 'Authorization: Bearer ' . $config['bearer_token'];
            }
            if (isset($config['hmac_secret'])) {
                if (!is_string($config['hmac_secret']) || $config['hmac_secret'] === '') {
                    throw new \RuntimeException();
                }
                $digest = hash_hmac_file('sha256', $file, $config['hmac_secret']);
                $headers[] = 'X-Content-HMAC-SHA256: ' . $digest;
            }
            $curl = curl_init($url);
            if ($curl === false) {
                throw new \RuntimeException();
            }
            try {
                $configured = curl_setopt_array($curl, [CURLOPT_UPLOAD => true, CURLOPT_CUSTOMREQUEST => 'POST',
                    CURLOPT_INFILE => $stream, CURLOPT_INFILESIZE => $size, CURLOPT_HTTPHEADER => $headers,
                    CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 300,
                    CURLOPT_WRITEFUNCTION => static fn ($handle, string $data): int => strlen($data)]);
                if (!$configured) {
                    throw new \RuntimeException();
                }
                $response = curl_exec($curl);
                $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
                if ($response === false || $status < 200 || $status >= 300) {
                    throw new \RuntimeException();
                }
            } finally {
                curl_close($curl);
            }
        } finally {
            fclose($stream);
        }
    }

    /** Server-only operational alerts. No profile text, order data or attachments leave with them. */
    public function alert(int $id, string $state): void
    {
        $config = $this->deploymentConfig->get('kramkit_order_export/alerts');
        if (!$config || !in_array($state, ['failed', 'held', 'action_failed'], true)) {
            return;
        }
        [$from, $to] = $this->addresses($config);
        $content = match ($state) {
            'held' => __('Order export run %1 has unconfirmed delivery. Check receipt before retrying. Later runs for this profile are paused.', $id),
            'action_failed' => __('File delivery succeeded for order export run %1. Order actions paused. Review the run and resume or skip the remaining actions. Do not resend the file.', $id),
            default => __('Order export run %1 failed before delivery. Check the run history and queue a new run after correcting the cause.', $id),
        };
        $text = $this->mimeParts->create(['content' => (string)$content, 'type' => 'text/plain']);
        $body = $this->mimeMessages->create(['parts' => [$text]]);
        $message = $this->messages->create(['body' => $body, 'from' => [new Address($from, null)],
            'to' => [new Address($to, null)], 'subject' => (string)__('Order export run %1 needs attention', $id)]);
        $this->transports->create(['message' => $message])->sendMessage();
    }

    private function addresses(array $config): array
    {
        $from = $config['from'] ?? null;
        $to = $config['to'] ?? null;
        if (
            !is_string($from) || !is_string($to) || !filter_var($from, FILTER_VALIDATE_EMAIL)
            || !filter_var($to, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $from . $to)
        ) {
            throw new \RuntimeException();
        }
        return [$from, $to];
    }

    private function email(array $config, string $file, string $name): void
    {
        [$from, $to] = $this->addresses($config);
        // Bound the read itself as well as the preliminary size check.
        $limit = 5 * 1024 * 1024;
        $size = filesize($file);
        if ($size === false || $size > $limit) {
            throw new \RuntimeException();
        }
        $content = file_get_contents($file, false, null, 0, $limit + 1);
        if ($content === false || strlen($content) > $limit) {
            throw new \RuntimeException();
        }
        $text = $this->mimeParts->create(['content' => (string)__('The requested order export is attached.'),
            'type' => 'text/plain']);
        $body = $this->mimeMessages->create(['parts' => [$text]]);
        if (!is_callable([$body, 'getMimeMessage']) || !is_callable([$text, 'getMimePart'])) {
            throw new \RuntimeException();
        }
        $body->getMimeMessage()->setBody(new MixedPart(
            $text->getMimePart(),
            new DataPart($content, $name, 'application/octet-stream', 'base64')
        ));
        $message = $this->messages->create(['body' => $body, 'from' => [new Address($from, null)],
            'to' => [new Address($to, null)], 'subject' => (string)__('Order export')]);
        $this->transports->create(['message' => $message])->sendMessage();
    }

    private function s3(array $config, string $file, string $name, int $jobId): void
    {
        $bucket = $config['bucket'] ?? null;
        $region = $config['region'] ?? null;
        $prefix = $config['prefix'] ?? '';
        if (
            !is_string($bucket) || !preg_match('/\A[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]\z/D', $bucket)
            || !is_string($region) || !preg_match('/\A[a-z0-9-]{1,64}\z/D', $region)
            || !is_string($prefix) || ($prefix !== '' && !preg_match('/\A[a-zA-Z0-9._\/-]{1,500}\z/D', $prefix))
            || str_contains('/' . $prefix . '/', '/../')
        ) {
            throw new \RuntimeException();
        }
        $size = filesize($file);
        $hash = hash_file('sha256', $file);
        $stream = fopen($file, 'rb');
        if ($size === false || $hash === false || $stream === false) {
            throw new \RuntimeException();
        }
        try {
            $client = new S3Client(['version' => 'latest', 'region' => $region]);
            $key = ($prefix === '' ? '' : rtrim($prefix, '/') . '/') . $jobId . '/' . $name;
            try {
                $client->putObject(['Bucket' => $bucket, 'Key' => $key, 'Body' => $stream,
                    'ContentLength' => $size, 'ContentType' => 'application/octet-stream',
                    'IfNoneMatch' => '*', 'ServerSideEncryption' => 'AES256',
                    'ChecksumSHA256' => base64_encode(hex2bin($hash)), 'Metadata' => ['sha256' => $hash]]);
            } catch (\Aws\Exception\AwsException $e) {
                if (!in_array($e->getStatusCode(), [409, 412], true)) {
                    throw $e;
                }
                $existing = $client->headObject(['Bucket' => $bucket, 'Key' => $key]);
                $metadata = $existing['Metadata'] ?? [];
                if (
                    ($existing['ContentLength'] ?? null) !== $size || !isset($metadata['sha256'])
                    || !is_string($metadata['sha256']) || !hash_equals($hash, $metadata['sha256'])
                    || ($existing['ServerSideEncryption'] ?? null) !== 'AES256'
                ) {
                    throw new \RuntimeException();
                }
            }
        } finally {
            fclose($stream);
        }
    }

    private function sftp(array $config, string $file, string $name): void
    {
        foreach (['host', 'username', 'host_key_sha256', 'directory'] as $key) {
            if (!isset($config[$key]) || !is_string($config[$key]) || $config[$key] === '') {
                throw new \RuntimeException();
            }
        }
        if (
            !str_starts_with($config['directory'], '/') || !isset($config['private_key'])
            || !is_string($config['private_key'])
        ) {
            throw new \RuntimeException();
        }
        $port = $config['port'] ?? 22;
        if (!is_int($port) || $port < 1 || $port > 65535) {
            throw new \RuntimeException();
        }
        $sftp = new SFTP($config['host'], $port, 15);
        $sftp->setTimeout(300);
        $hostKey = $sftp->getServerPublicHostKey();
        if (!is_string($hostKey)) {
            throw new \RuntimeException();
        }
        $key = PublicKeyLoader::loadPublicKey($hostKey);
        $fingerprint = $key->getFingerprint('sha256');
        if (!is_string($fingerprint) || !hash_equals($config['host_key_sha256'], 'SHA256:' . $fingerprint)) {
            throw new \RuntimeException();
        }
        $private = PublicKeyLoader::loadPrivateKey($config['private_key'], $config['passphrase'] ?? false);
        if (!$sftp->login($config['username'], $private)) {
            throw new \RuntimeException();
        }
        $target = rtrim($config['directory'], '/') . '/' . $name;
        $temporary = $target . '.' . bin2hex(random_bytes(16)) . '.part';
        try {
            if (!$sftp->put($temporary, $file, SFTP::SOURCE_LOCAL_FILE) || !$sftp->rename($temporary, $target)) {
                throw new \RuntimeException();
            }
        } finally {
            $sftp->delete($temporary);
            $sftp->disconnect();
        }
    }
}
