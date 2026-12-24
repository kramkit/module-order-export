<?php

declare(strict_types=1);

use KramKit\OrderExport\Model\Output\DocumentTemplate;
use KramKit\OrderExport\Model\Output\Writer;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

// Keep this process independent of Magento, its connections and its deployment configuration.
$root = __DIR__ . '/../Model/Output/';
$engine = $argv[1] ?? '';
if (!in_array($engine, ['fragment', 'twig', 'xslt'], true)) {
    exit(2);
}
if ($engine !== 'fragment' && function_exists('posix_setrlimit')) {
    if (PHP_OS_FAMILY === 'Linux') {
        $limit = 512 * 1024 * 1024;
        posix_setrlimit(POSIX_RLIMIT_AS, $limit, $limit);
    }
    posix_setrlimit(POSIX_RLIMIT_CPU, 15, 15);
}
if ($engine === 'twig') {
    $source = $argv[2] ?? '';
    spl_autoload_register(static function (string $class) use ($source): void {
        if (str_starts_with($class, 'Twig\\') && preg_match('/^[a-z0-9_\\\\]+$/iD', $class)) {
            $file = $source . '/' . str_replace('\\', '/', substr($class, 5)) . '.php';
            if (is_file($file)) {
                require $file;
            }
        }
    });
    foreach (['core', 'debug', 'escaper', 'string_loader'] as $resource) {
        require $source . '/Resources/' . $resource . '.php';
    }
}

$read = static function (int $size): string {
    $data = '';
    while (strlen($data) < $size) {
        $chunk = fread(STDIN, min(65536, $size - strlen($data)));
        if ($chunk === false || $chunk === '') {
            exit(3);
        }
        $data .= $chunk;
    }
    return $data;
};
require $root . ($engine === 'fragment' ? 'Writer.php' : 'DocumentTemplate.php');
try {
    do {
        $length = unpack('Nbytes', $read(4))['bytes'];
        if (!$length || $length > 16777216) {
            exit(4);
        }
        $request = json_decode($read($length), true, 16, JSON_THROW_ON_ERROR);
        $buffer = fopen('php://memory', 'w+b');
        if ($engine === 'fragment') {
            (new Writer())->fragment($buffer, $request['profile'], $request['rows'], $request['offset']);
        } else {
            $output = (new DocumentTemplate())->render($engine, $request['template'], $request['records']);
            if ($request['probe'] ?? false) {
                $output = '1';
            }
            if ($output === '' || strlen($output) > 16777216) {
                fwrite(STDOUT, pack('N', $output === '' ? 0x70000001 : 0x70000002));
                exit(5);
            }
            if (!mb_check_encoding($output, 'UTF-8') || fwrite($buffer, $output) !== strlen($output)) {
                exit(5);
            }
        }
        unset($request, $output);
        $size = ftell($buffer);
        if (
            !$size || !rewind($buffer) || fwrite(STDOUT, pack('N', $size)) !== 4
            || stream_copy_to_stream($buffer, STDOUT) !== $size || !fflush(STDOUT)
        ) {
            exit(6);
        }
        fclose($buffer);
    } while ($engine === 'fragment');
} catch (Throwable $failure) {
    // A numeric source line is the only diagnostic allowed to leave this process.
    if ($engine !== 'fragment' && $failure->getCode() > 0 && $failure->getCode() <= 65536) {
        fwrite(STDOUT, pack('N', 0x60000000 + (int)$failure->getCode()));
    }
    exit(7);
}
