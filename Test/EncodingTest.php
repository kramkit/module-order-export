<?php

declare(strict_types=1);

use KramKit\OrderExport\Model\Output\Encoding;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

require __DIR__ . '/../Model/Output/Encoding.php';

$dir = sys_get_temp_dir() . '/encoding-test-' . bin2hex(random_bytes(8));
if (!mkdir($dir, 0700)) {
    throw new RuntimeException('Cannot create test directory.');
}
$path = $dir . '/export';
$check = static function (bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
};
try {
    foreach (Encoding::OPTIONS as $encoding => $label) {
        $source = "'=SUM(A1:A2),0,\"quoted\"\r\n" . str_repeat('a', 65535) . "é\tend\n";
        if ($encoding === 'windows-1251') {
            $source = str_replace('é', "\u{0416}", $source);
        }
        if ($encoding === 'shift_jis') {
            $source = str_replace('é', '漢', $source);
        }
        file_put_contents($path, $source);
        Encoding::convert($path, $encoding, false);
        $actual = file_get_contents($path);
        $check(iconv($encoding, 'UTF-8', $actual) === $source, "Round trip failed for $encoding");
    }
    foreach (['utf-8' => "\xEF\xBB\xBF", 'utf-16le' => "\xFF\xFE"] as $encoding => $marker) {
        $source = str_repeat('x', 65535) . "😀\0\t\r\n" . str_repeat('y', 200000);
        file_put_contents($path, $source);
        Encoding::convert($path, $encoding, true);
        $actual = file_get_contents($path);
        $check(str_starts_with($actual, $marker), 'Missing BOM');
        $check(iconv($encoding, 'UTF-8', substr($actual, strlen($marker))) === $source, 'BOM round trip failed');
    }
    foreach ([["secret\xF0\x9F", 'utf-8', false], ["secret😀", 'windows-1252', false], ['secret', 'windows-1252', true], ['secret', 'unknown', false]] as [$source, $encoding, $bom]) {
        file_put_contents($path, $source);
        try {
            Encoding::convert($path, $encoding, $bom);
            throw new RuntimeException('Expected conversion failure');
        } catch (InvalidArgumentException | RuntimeException $e) {
            $check($e->getMessage() !== 'Expected conversion failure', 'Expected conversion failure');
            $check(!str_contains($e->getMessage(), 'secret'), 'Error disclosed input');
        }
        $check(file_get_contents($path) === $source, 'Failure changed source');
        $check(count(scandir($dir)) === 3, 'Temporary file remains');
    }
    echo "Encoding tests passed\n";
} finally {
    foreach (glob($dir . '/*') ?: [] as $file) {
        unlink($file);
    }
    foreach (glob($dir . '/.encoding-*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($dir);
}
