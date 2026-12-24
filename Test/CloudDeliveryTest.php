<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Test;

use Closure;
use LogicException;
use RuntimeException;
use Throwable;
use KramKit\OrderExport\Model\Delivery\CloudArtifact;
use KramKit\OrderExport\Model\Delivery\CloudOAuth;
use KramKit\OrderExport\Model\Delivery\CloudResponse;
use KramKit\OrderExport\Model\Delivery\CloudTransport;
use KramKit\OrderExport\Model\Delivery\Destinations;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Mail\EmailMessageInterfaceFactory;
use Magento\Framework\Mail\MimeMessageInterfaceFactory;
use Magento\Framework\Mail\MimePartInterfaceFactory;
use Magento\Framework\Mail\TransportInterfaceFactory;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

require __DIR__ . '/Fixtures/Services.php';
foreach (['CloudTransport', 'CloudResponse', 'CloudOAuth', 'CloudArtifact', 'GoogleDrive', 'Dropbox', 'Destinations'] as $class) {
    require __DIR__ . '/../Model/Delivery/' . $class . '.php';
}

function checkCloud(bool $condition, string $message): void
{
    if (!$condition) {
        throw new LogicException($message);
    }
}

final class CloudTranscript extends CloudTransport
{
    private array $steps = [];
    private ?Throwable $error = null;

    public function expect(
        string $method,
        string $url,
        int $status,
        array $data = [],
        array $responseHeaders = [],
        ?Closure $check = null
    ): void {
        $this->steps[] = [$method, $url, new CloudResponse($status, $responseHeaders, json_encode($data, JSON_THROW_ON_ERROR)), $check];
    }

    public function request(string $method, string $url, array $headers = [], string $body = ''): CloudResponse
    {
        try {
            $step = array_shift($this->steps);
            checkCloud($step !== null && $step[0] === $method && $step[1] === $url, "Unexpected {$method} {$url}");
            $step[3]?->__invoke($body, $headers);
            return $step[2];
        } catch (Throwable $e) {
            $this->error = $e;
            throw $e;
        }
    }

    public function done(): void
    {
        if ($this->error) {
            throw $this->error;
        }
        checkCloud($this->steps === [], 'Cloud requests are missing from the transcript');
    }
}

function cloudDestination(array $config, CloudTranscript $transport): Destinations
{
    $deployment = new DeploymentConfig(['kramkit_order_export/destinations' => ['cloud' => $config + ['label' => 'Cloud storage']]]);
    return new Destinations(
        $deployment,
        new MimePartInterfaceFactory(),
        new MimeMessageInterfaceFactory(),
        new EmailMessageInterfaceFactory(),
        new TransportInterfaceFactory(),
        $transport
    );
}

function rejectedCloud(Destinations $destination, string $file): void
{
    try {
        $destination->send('cloud', $file, 'orders.csv', 42);
    } catch (RuntimeException $e) {
        checkCloud(
            $e->getMessage() === 'Export delivery failed. Check the server configuration.' && $e->getPrevious() === null,
            'Cloud failure leaked details'
        );
        return;
    }
    throw new LogicException('Expected cloud delivery failure');
}

function requestHeader(array $headers, string $name): string
{
    foreach ($headers as $header) {
        if (str_starts_with($header, $name . ': ')) {
            return substr($header, strlen($name) + 2);
        }
    }
    throw new LogicException('Expected request header ' . $name);
}

function expectOAuth(CloudTranscript $http, string $url, string $token): void
{
    $http->expect(
        'POST',
        $url,
        200,
        ['token_type' => 'bearer', 'access_token' => $token],
        [],
        static function (string $body, array $headers): void {
            parse_str($body, $data);
            checkCloud(
                $data === ['client_id' => 'sample-app', 'client_secret' => 'sample+secret', 'refresh_token' => 'sample/token',
                'grant_type' => 'refresh_token'] && $headers === ['Content-Type: application/x-www-form-urlencoded'],
                'OAuth exchange body or headers differ'
            );
        }
    );
}

$file = tempnam(sys_get_temp_dir(), 'delivery-test-');
checkCloud($file !== false, 'Could not open test artifact');
$reservation = $file . '.drive-reservation';
$chunkSize = CloudArtifact::CHUNK_SIZE;
$driveApi = 'https://www.googleapis.com/drive/v3/files';
$driveUpload = 'https://www.googleapis.com/upload/drive/v3/files';
$search = $driveApi . '?q=' . rawurlencode("'folder-1' in parents and name = '42-orders.csv' and trashed = false")
    . '&fields=files%28id%29%2CincompleteSearch%2CnextPageToken&pageSize=2&supportsAllDrives=true&includeItemsFromAllDrives=true';
$generate = $driveApi . '/generateIds?count=1&space=drive&type=files';
$driveMetadata = $driveApi . '/reserved-id?supportsAllDrives=true&fields=id%2Cname%2Cparents%2Ctrashed%2Csize%2Csha256Checksum%2Cmd5Checksum';
$driveStart = $driveUpload . '?uploadType=resumable&supportsAllDrives=true';
$driveSession = $driveUpload . '?uploadType=resumable&upload_id=sample-session';
$driveConfig = ['type' => 'google_drive', 'folder_id' => 'folder-1'];
$dropboxConfig = ['type' => 'dropbox', 'directory' => '/Bücher'];
$fixedToken = ['access_token' => 'sample-access'];
$refresh = ['client_id' => 'sample-app', 'client_secret' => 'sample+secret', 'refresh_token' => 'sample/token'];
$metadataUrl = 'https://api.dropboxapi.com/2/files/get_metadata';
$dropboxUpload = 'https://content.dropboxapi.com/2/files/';
$missing = ['error' => ['.tag' => 'path', 'path' => ['.tag' => 'not_found']]];
$commit = ['path' => '/Bücher/42-orders.csv', 'mode' => 'add', 'autorename' => false, 'strict_conflict' => true];

try {
    // Drive confirms a completed upload by its reserved ID, even after a lost final response.
    $payload = str_repeat('a', $chunkSize) . 'end';
    file_put_contents($file, $payload);
    $size = strlen($payload);
    $driveResult = ['id' => 'reserved-id', 'name' => '42-orders.csv', 'parents' => ['folder-1'], 'trashed' => false,
        'size' => (string)$size, 'sha256Checksum' => hash('sha256', $payload)];
    $http = new CloudTranscript();
    expectOAuth($http, CloudOAuth::GOOGLE, 'old-access');
    $http->expect('GET', $search, 401, [], [], static function (string $body, array $headers): void {
        checkCloud(requestHeader($headers, 'Authorization') === 'Bearer old-access', 'First token not applied');
    });
    expectOAuth($http, CloudOAuth::GOOGLE, 'renewed-access');
    $http->expect('GET', $search, 200, ['files' => []], [], static function (string $body, array $headers): void {
        checkCloud(requestHeader($headers, 'Authorization') === 'Bearer renewed-access', 'Fresh token not applied');
    });
    $http->expect('GET', $generate, 200, ['ids' => ['reserved-id']]);
    $http->expect(
        'POST',
        $driveStart,
        200,
        [],
        ['location' => $driveSession],
        static function (string $body, array $headers) use ($reservation, $driveResult, $size): void {
            $metadata = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
            $saved = json_decode(file_get_contents($reservation), true, 8, JSON_THROW_ON_ERROR);
            checkCloud($metadata === ['id' => 'reserved-id', 'name' => '42-orders.csv', 'parents' => ['folder-1'],
                'mimeType' => 'application/octet-stream'], 'Unexpected Drive create metadata');
            checkCloud($saved === ['folder' => 'folder-1', 'name' => '42-orders.csv',
                'sha256' => $driveResult['sha256Checksum'], 'id' => 'reserved-id'], 'Drive identity was not saved before upload');
            checkCloud(
                (fileperms($reservation) & 0777) === 0600 && requestHeader($headers, 'X-Upload-Content-Length') === (string)$size,
                'Unexpected Drive reservation permissions or upload length'
            );
        }
    );
    $http->expect('PUT', $driveSession, 503, [], [], static function (string $body, array $headers) use ($chunkSize, $size): void {
        checkCloud(strlen($body) === $chunkSize && trim($body, 'a') === ''
            && requestHeader($headers, 'Content-Range') === 'bytes 0-' . ($chunkSize - 1) . '/' . $size, 'First Drive chunk differs');
    });
    // The provider confirms a partial prefix of the first chunk. Restart at that byte offset.
    $http->expect(
        'PUT',
        $driveSession,
        308,
        [],
        ['range' => 'bytes=0-' . ($chunkSize - 3)],
        static function (string $body, array $headers) use ($size): void {
            checkCloud($body === '' && requestHeader($headers, 'Content-Range') === 'bytes */' . $size, 'Drive status query differs');
        }
    );
    $http->expect('PUT', $driveSession, 0, [], [], static function (string $body, array $headers) use ($chunkSize, $size): void {
        checkCloud($body === 'aaend' && requestHeader($headers, 'Content-Range') === 'bytes ' . ($chunkSize - 2)
            . '-' . ($size - 1) . '/' . $size, 'Drive resumed at an incorrect offset');
    });
    $http->expect('PUT', $driveSession, 200);
    $http->expect('GET', $driveMetadata, 200, $driveResult);
    cloudDestination($driveConfig + $refresh, $http)->send('cloud', $file, 'orders.csv', 42);
    $http->done();

    $http = new CloudTranscript();
    $http->expect('GET', $driveMetadata, 404);
    $http->expect('POST', $driveStart, 409);
    $http->expect('GET', $driveMetadata, 200, $driveResult);
    cloudDestination($driveConfig + $fixedToken, $http)->send('cloud', $file, 'orders.csv', 42);
    $http->done();

    $http = new CloudTranscript();
    $http->expect('GET', $driveMetadata, 200, array_replace($driveResult, ['sha256Checksum' => str_repeat('0', 64)]));
    rejectedCloud(cloudDestination($driveConfig + $fixedToken, $http), $file);
    $http->done();
    unlink($reservation);

    $http = new CloudTranscript();
    $http->expect('GET', $search, 200, ['files' => [['id' => 'existing-unrelated-id']]]);
    rejectedCloud(cloudDestination($driveConfig + $fixedToken, $http), $file);
    $http->done();

    $http = new CloudTranscript();
    $http->expect('GET', $search, 200, ['files' => []]);
    $http->expect('GET', $generate, 200, ['ids' => ['reserved-id']]);
    $http->expect('POST', $driveStart, 200, [], ['location' => 'https://www.googleapis.com.attacker.invalid/token']);
    rejectedCloud(cloudDestination($driveConfig + $fixedToken, $http), $file);
    $http->done();
    unlink($reservation);

    file_put_contents($file, '');
    $http = new CloudTranscript();
    $http->expect('GET', $search, 200, ['files' => []]);
    $http->expect('GET', $generate, 200, ['ids' => ['reserved-id']]);
    $http->expect(
        'POST',
        $driveUpload . '?uploadType=multipart&supportsAllDrives=true',
        200,
        [],
        [],
        static function (string $body, array $headers): void {
            $type = requestHeader($headers, 'Content-Type');
            checkCloud(
                str_starts_with($type, 'multipart/related; boundary=kramkit-')
                && str_contains($body, '{"id":"reserved-id","name":"42-orders.csv"')
                && str_contains($body, "Content-Type: application/octet-stream\r\n\r\n\r\n--"),
                'Empty Drive upload differs'
            );
        }
    );
    $http->expect('GET', $driveMetadata, 200, array_diff_key($driveResult, ['sha256Checksum' => true, 'size' => true])
        + ['size' => '0', 'md5Checksum' => md5('')]);
    cloudDestination($driveConfig + $fixedToken, $http)->send('cloud', $file, 'orders.csv', 42);
    $http->done();
    unlink($reservation);

    // Dropbox retries one uncertain append at the same offset and verifies a conflicting finish.
    file_put_contents($file, $payload);
    $dropboxHash = hash('sha256', hash('sha256', substr($payload, 0, $chunkSize), true) . hash('sha256', 'end', true));
    $dropboxResult = ['.tag' => 'file', 'path_lower' => '/bücher/42-orders.csv', 'size' => $size, 'content_hash' => $dropboxHash];
    $http = new CloudTranscript();
    expectOAuth($http, CloudOAuth::DROPBOX, 'dropbox-access');
    $http->expect('POST', $metadataUrl, 409, $missing, [], static function (string $body, array $headers) use ($commit): void {
        checkCloud(json_decode($body, true, 8, JSON_THROW_ON_ERROR) === ['path' => $commit['path']]
            && requestHeader($headers, 'Authorization') === 'Bearer dropbox-access', 'Dropbox lookup differs');
    });
    $http->expect('POST', $dropboxUpload . 'upload_session/start', 200, ['session_id' => 'session:123']);
    $checkFirstAppend = static function (string $body, array $headers) use ($chunkSize): void {
        $args = json_decode(requestHeader($headers, 'Dropbox-API-Arg'), true, 8, JSON_THROW_ON_ERROR);
        checkCloud($args === ['cursor' => ['session_id' => 'session:123', 'offset' => 0], 'close' => false,
            'content_hash' => hash('sha256', hash('sha256', $body, true))] && strlen($body) === $chunkSize
            && trim($body, 'a') === '', 'First Dropbox chunk differs');
    };
    $http->expect('POST', $dropboxUpload . 'upload_session/append_v2', 503, [], [], $checkFirstAppend);
    $http->expect('POST', $dropboxUpload . 'upload_session/append_v2', 409, ['error' => [
        '.tag' => 'incorrect_offset', 'correct_offset' => $chunkSize,
    ]], [], $checkFirstAppend);
    $http->expect(
        'POST',
        $dropboxUpload . 'upload_session/append_v2',
        200,
        [],
        [],
        static function (string $body, array $headers) use ($chunkSize): void {
            $args = json_decode(requestHeader($headers, 'Dropbox-API-Arg'), true, 8, JSON_THROW_ON_ERROR);
            checkCloud($args['cursor']['offset'] === $chunkSize && $body === 'end', 'Final Dropbox chunk differs');
        }
    );
    $http->expect(
        'POST',
        $dropboxUpload . 'upload_session/finish',
        409,
        [],
        [],
        static function (string $body, array $headers) use ($commit, $size): void {
            $encoded = requestHeader($headers, 'Dropbox-API-Arg');
            checkCloud($body === '' && str_contains($encoded, '\\u00fc') && json_decode($encoded, true, 8, JSON_THROW_ON_ERROR)
                === ['cursor' => ['session_id' => 'session:123', 'offset' => $size], 'commit' => $commit], 'Dropbox commit differs');
        }
    );
    $http->expect('POST', $metadataUrl, 200, $dropboxResult);
    cloudDestination($dropboxConfig + $refresh, $http)->send('cloud', $file, 'orders.csv', 42);
    $http->done();

    $http = new CloudTranscript();
    $http->expect('POST', $metadataUrl, 200, $dropboxResult);
    cloudDestination($dropboxConfig + $fixedToken, $http)->send('cloud', $file, 'orders.csv', 42);
    $http->done();

    $http = new CloudTranscript();
    $http->expect('POST', $metadataUrl, 200, array_replace($dropboxResult, ['content_hash' => str_repeat('0', 64)]));
    rejectedCloud(cloudDestination($dropboxConfig + $fixedToken, $http), $file);
    $http->done();

    $http = new CloudTranscript();
    $http->expect('POST', $metadataUrl, 409, $missing);
    $http->expect('POST', $dropboxUpload . 'upload_session/start', 200, ['session_id' => 'session:123']);
    $http->expect('POST', $dropboxUpload . 'upload_session/append_v2', 409, ['error' => [
        '.tag' => 'incorrect_offset', 'correct_offset' => $chunkSize - 1,
    ]]);
    rejectedCloud(cloudDestination($dropboxConfig + $fixedToken, $http), $file);
    $http->done();

    file_put_contents($file, substr($payload, 0, $chunkSize));
    $blockHash = hash('sha256', hash('sha256', substr($payload, 0, $chunkSize), true));
    $http = new CloudTranscript();
    $http->expect('POST', $metadataUrl, 409, $missing);
    $http->expect(
        'POST',
        $dropboxUpload . 'upload',
        200,
        array_replace($dropboxResult, ['size' => $chunkSize, 'content_hash' => $blockHash]),
        [],
        static function (string $body, array $headers) use ($chunkSize, $blockHash, $commit): void {
            checkCloud(strlen($body) === $chunkSize && json_decode(requestHeader($headers, 'Dropbox-API-Arg'), true, 8, JSON_THROW_ON_ERROR)
                === $commit + ['content_hash' => $blockHash], 'Dropbox single request differs at exact chunk boundary');
        }
    );
    cloudDestination($dropboxConfig + $fixedToken, $http)->send('cloud', $file, 'orders.csv', 42);
    $http->done();

    $http = new CloudTranscript();
    rejectedCloud(cloudDestination($driveConfig + ['access_token' => "bad\r\nsecret"], $http), $file);
    rejectedCloud(cloudDestination(['type' => 'dropbox', 'directory' => '/parent/../secret'] + $fixedToken, $http), $file);
    $http->done();
} finally {
    if (is_file($reservation)) {
        unlink($reservation);
    }
    unlink($file);
}
echo "Cloud delivery tests passed\n";
