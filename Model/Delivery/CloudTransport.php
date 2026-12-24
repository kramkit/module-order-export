<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model\Delivery;

class CloudTransport
{
    private const MAX_RESPONSE = 1048576;
    private const MAX_HEADERS = 65536;

    public function request(string $method, string $url, array $headers = [], string $body = ''): CloudResponse
    {
        if (
            !preg_match(
                '~\Ahttps://(?:www\.googleapis\.com|oauth2\.googleapis\.com|(?:api|content)\.dropboxapi\.com)/[\x21-\x7e]+\z~D',
                $url
            )
        ) {
            throw new \RuntimeException();
        }
        $curl = curl_init($url);
        if ($curl === false) {
            throw new \RuntimeException();
        }
        $response = '';
        $responseHeaders = [];
        $headerBytes = 0;
        try {
            $options = [
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => [...$headers, 'Expect:'],
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 300,
                CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHeaders, &$headerBytes): int {
                    $length = strlen($line);
                    $headerBytes += $length;
                    if ($headerBytes > self::MAX_HEADERS) {
                        return 0;
                    }
                    if (str_starts_with($line, 'HTTP/')) {
                        $responseHeaders = [];
                    } elseif (str_contains($line, ':')) {
                        [$name, $value] = explode(':', $line, 2);
                        $name = strtolower($name);
                        if (in_array($name, ['range', 'location'], true)) {
                            if (isset($responseHeaders[$name])) {
                                return 0;
                            }
                            $responseHeaders[$name] = trim($value);
                        }
                    }
                    return $length;
                },
                CURLOPT_WRITEFUNCTION => static function ($handle, string $data) use (&$response): int {
                    $length = strlen($data);
                    if (strlen($response) + $length > self::MAX_RESPONSE) {
                        return 0;
                    }
                    $response .= $data;
                    return $length;
                },
            ];
            if ($method !== 'GET') {
                $options[CURLOPT_POSTFIELDS] = $body;
            }
            if (!curl_setopt_array($curl, $options)) {
                throw new \RuntimeException();
            }
            if (curl_exec($curl) === false) {
                return new CloudResponse(0);
            }
            return new CloudResponse(curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $responseHeaders, $response);
        } finally {
            curl_close($curl);
        }
    }
}
