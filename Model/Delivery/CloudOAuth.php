<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model\Delivery;

final class CloudOAuth
{
    public const GOOGLE = 'https://oauth2.googleapis.com/token';
    public const DROPBOX = 'https://api.dropboxapi.com/oauth2/token';

    private ?string $token = null;
    private array $refresh = [];

    public function __construct(
        private readonly CloudTransport $transport,
        private readonly string $tokenUrl,
        array $config
    ) {
        if (!in_array($tokenUrl, [self::GOOGLE, self::DROPBOX], true)) {
            throw new \RuntimeException();
        }
        $keys = ['client_id', 'client_secret', 'refresh_token'];
        if (array_key_exists('access_token', $config)) {
            if (array_intersect($keys, array_keys($config))) {
                throw new \RuntimeException();
            }
            $this->token = $this->credential($config['access_token']);
            return;
        }
        foreach ($keys as $key) {
            $this->refresh[$key] = $this->credential($config[$key] ?? null);
        }
        $this->refresh['grant_type'] = 'refresh_token';
    }

    public function request(string $method, string $url, array $headers = [], string $body = ''): CloudResponse
    {
        $response = $this->authorized($method, $url, $headers, $body);
        if ($response->status === 401 && $this->refresh) {
            $this->token = null;
            return $this->authorized($method, $url, $headers, $body);
        }
        return $response;
    }

    private function authorized(string $method, string $url, array $headers, string $body): CloudResponse
    {
        if ($this->token === null) {
            $result = $this->transport->request(
                'POST',
                $this->tokenUrl,
                ['Content-Type: application/x-www-form-urlencoded'],
                http_build_query($this->refresh, '', '&', PHP_QUERY_RFC3986)
            );
            $data = $result->json();
            if (!$result->successful() || !is_string($data['token_type'] ?? null) || strcasecmp($data['token_type'], 'Bearer')) {
                throw new \RuntimeException();
            }
            $this->token = $this->credential($data['access_token'] ?? null);
        }
        $headers[] = 'Authorization: Bearer ' . $this->token;
        return $this->transport->request($method, $url, $headers, $body);
    }

    private function credential(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/\A[\x21-\x7e]{1,8192}\z/D', $value)) {
            throw new \RuntimeException();
        }
        return $value;
    }
}
