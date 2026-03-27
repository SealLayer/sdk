<?php

namespace SealLayer;

interface TransportInterface
{
    public function request(string $method, string $url, array $options = []): array;
}

class CurlTransport implements TransportInterface
{
    public function request(string $method, string $url, array $options = []): array
    {
        $headers = $options["headers"] ?? [];
        $jsonBody = $options["json_body"] ?? null;
        $timeoutSec = $options["timeout_sec"] ?? 10;

        $ch = curl_init($url);
        if ($ch === false) {
            throw new NetworkError("curl init failed");
        }
        $requestHeaders = [];
        foreach ($headers as $k => $v) {
            $requestHeaders[] = $k . ": " . $v;
        }
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $requestHeaders);
        curl_setopt($ch, CURLOPT_TIMEOUT, (int)$timeoutSec);
        if ($jsonBody !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($jsonBody));
        }
        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new NetworkError($err);
        }
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            $data = [];
        }
        return [
            "status_code" => $status,
            "json_data" => $data,
            "headers" => [],
        ];
    }
}

class MockTransport implements TransportInterface
{
    private $handler;

    public function __construct(callable $handler)
    {
        $this->handler = $handler;
    }

    public function request(string $method, string $url, array $options = []): array
    {
        $handler = $this->handler;
        return $handler($method, $url, $options["json_body"] ?? null);
    }
}

