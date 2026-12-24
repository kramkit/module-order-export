<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

require __DIR__ . '/Fixtures/Services.php';
require __DIR__ . '/../Model/Delivery/Destinations.php';
$config = new \Magento\Framework\App\DeploymentConfig(['kramkit_order_export/alerts' => ['from' => 'sender@example.com', 'to' => 'operations@example.com'],
    'kramkit_order_export/destinations' => [
    'local' => ['type' => 'https', 'label' => 'Override'],
    'valid' => ['type' => 'https', 'label' => 'Endpoint', 'url' => 'http://secret.example'],
    'bad alias' => ['type' => 'sftp', 'label' => 'Bad'],
    'unknown' => ['type' => 'other', 'label' => 'Unknown'],
    'email' => ['type' => 'email', 'label' => 'Email', 'from' => 'sender@example.com', 'to' => 'recipient@example.com'],
    's3' => ['type' => 's3', 'label' => 'S3', 'bucket' => 'example-bucket', 'region' => 'us-east-1', 'prefix' => 'exports'],
    'drive' => ['type' => 'google_drive', 'label' => 'Google Drive'],
    'dropbox' => ['type' => 'dropbox', 'label' => 'Dropbox'],
]]);
$delivery = new \KramKit\OrderExport\Model\Delivery\Destinations($config, new \Magento\Framework\Mail\MimePartInterfaceFactory(), new \Magento\Framework\Mail\MimeMessageInterfaceFactory(), new \Magento\Framework\Mail\EmailMessageInterfaceFactory(), new \Magento\Framework\Mail\TransportInterfaceFactory());
if (
    $delivery->options() !== ['local' => 'Private archive', 'valid' => 'Endpoint', 'email' => 'Email', 's3' => 'S3',
    'drive' => 'Google Drive', 'dropbox' => 'Dropbox']
) {
    throw new \RuntimeException('Options filtering failed');
}
$delivery->send('local', '', '', 0);
$file = tempnam(sys_get_temp_dir(), 'delivery-test-');
try {
    file_put_contents($file, 'example');
    $delivery->send('email', $file, 'export.csv', 1);
    if (
        TestMail::$sent !== 1 || TestMail::$message['to'][0]->email !== 'recipient@example.com'
        || TestMail::$body->attachment->content !== 'example' || TestMail::$body->attachment->name !== 'export.csv'
    ) {
        throw new \RuntimeException('Email attachment failed');
    }
    file_put_contents($file, str_repeat('x', 5 * 1024 * 1024 + 1));
    try {
        $delivery->send('email', $file, 'export.csv', 1);
        throw new \LogicException('Expected size failure');
    } catch (\RuntimeException $e) {
        if (TestMail::$sent !== 1) {
            throw $e;
        }
    }
    file_put_contents($file, 'example');
    $delivery->send('s3', $file, 'export.csv', 42);
    $put = \Aws\S3\S3Client::$calls[1][1];
    if (
        $put['Key'] !== 'exports/42/export.csv' || $put['IfNoneMatch'] !== '*'
        || $put['ServerSideEncryption'] !== 'AES256' || $put['Metadata']['sha256'] !== hash('sha256', 'example')
        || $put['ChecksumSHA256'] !== base64_encode(hash('sha256', 'example', true))
    ) {
        throw new \RuntimeException('S3 request failed');
    }
    \Aws\S3\S3Client::$mode = 'same';
    $delivery->send('s3', $file, 'export.csv', 42);
    \Aws\S3\S3Client::$mode = 'different';
    try {
        $delivery->send('s3', $file, 'export.csv', 42);
        throw new \LogicException('Expected S3 conflict');
    } catch (\RuntimeException $e) {
        if ($e->getMessage() !== 'Export delivery failed. Check the server configuration.') {
            throw $e;
        }
    }

    foreach (
        [['valid', $file, 'export.csv', 1], ['missing', $file, 'export.csv', 1],
              ['valid', $file, '../bad', 1], ['valid', $file, 'export.csv', 0]] as $args
    ) {
        try {
            $delivery->send(...$args);
            throw new \LogicException('Expected failure');
        } catch (\RuntimeException $e) {
            if ($e->getMessage() !== 'Export delivery failed. Check the server configuration.') {
                throw $e;
            }
        }
    }
} finally {
    unlink($file);
}
TestMail::$body = null;
$delivery->alert(42, 'complete');
$delivery->alert(42, 'failed');
$delivery->alert(43, 'held');
if (TestMail::$sent !== 3 || TestMail::$message['to'][0]->email !== 'operations@example.com' || TestMail::$body !== null) {
    throw new \RuntimeException('Expected separate attachment-free alerts for failure and unconfirmed delivery.');
}
$delivery->alert(44, 'action_failed');
if (
    TestMail::$sent !== 4 || TestMail::$body !== null || !str_contains(TestMail::$text, 'Order actions paused')
    || !str_contains(TestMail::$text, 'Do not resend the file.')
) {
    throw new \RuntimeException('Expected an attachment-free alert with guidance to resolve order actions.');
}
echo "Delivery tests passed\n";
