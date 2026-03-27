<?php

namespace SealLayer;

class SealLayerClient
{
    private string $baseUrl;
    private TransportInterface $transport;
    private $logger;
    private $telemetry;
    private int $timeoutSec;

    public function __construct(
        string $baseUrl,
        ?TransportInterface $transport = null,
        ?callable $logger = null,
        ?callable $telemetry = null,
        int $timeoutSec = 10
    ) {
        $this->baseUrl = rtrim($baseUrl, "/");
        $this->transport = $transport ?? new CurlTransport();
        $this->logger = $logger;
        $this->telemetry = $telemetry;
        $this->timeoutSec = $timeoutSec;
    }

    public function health(): array
    {
        return $this->request("GET", "/healthz", [], null, ["max_retries" => 0])["json_data"];
    }

    public function configPublic(): array
    {
        return $this->request("GET", "/v1/config/public", [], null, ["max_retries" => 0])["json_data"];
    }

    public function sealHash(string $contentHash, array $options = []): array
    {
        $this->validateHash($contentHash);
        $retry = $this->mergeRetry($options["retry"] ?? []);
        $idempotencyKey = $options["idempotency_key"] ?? $this->uuidv4();
        $resp = $this->request(
            "POST",
            "/v1/seal",
            ["Idempotency-Key" => $idempotencyKey],
            ["content_hash" => $contentHash],
            $retry
        );
        $payload = $resp["json_data"];
        $statusCode = $resp["status_code"];
        if ($statusCode === 200) {
            return array_merge(["status" => "pushed"], $payload);
        }
        if ($statusCode === 202) {
            $wait = (bool)($options["wait"] ?? false);
            if (!$wait) {
                return array_merge(["status" => "processing"], $payload);
            }
            $batchId = $payload["batch_id"] ?? "";
            if (!$batchId) {
                throw new ApiError("missing batch_id in 202 response", ["payload" => $payload]);
            }
            $final = $this->waitUntilComplete($batchId, $options["wait_options"] ?? [], $retry);
            if (($final["status"] ?? "") === "pushed") {
                return array_merge($payload, $final);
            }
            throw new BatchFailedError("batch failed", ["payload" => $final]);
        }
        $this->raiseApiError($resp);
        return [];
    }

    public function sealFile(string $path, array $options = []): array
    {
        $hash = hash_file("sha256", $path);
        if (!$hash) {
            throw new ValidationError("cannot hash file");
        }
        return $this->sealHash($hash, $options);
    }

    public function sealText(string $text, array $options = []): array
    {
        $normalized = trim($text);
        if ($normalized === "") {
            throw new ValidationError("text cannot be empty after trim");
        }
        $hash = hash("sha256", $normalized);
        return $this->sealHash($hash, $options);
    }

    public function getStatus(string $batchId, array $retry = []): array
    {
        if ($batchId === "") {
            throw new ValidationError("batch_id required");
        }
        $policy = $this->mergeRetry($retry);
        $policy["max_retries"] = $retry["max_retries"] ?? 0;
        $resp = $this->request("GET", "/v1/status/" . rawurlencode($batchId), [], null, $policy);
        if ($resp["status_code"] === 200 || $resp["status_code"] === 404) {
            return $resp["json_data"];
        }
        $this->raiseApiError($resp);
        return [];
    }

    public function waitUntilComplete(string $batchId, array $waitOptions = [], array $retry = []): array
    {
        $timeoutSec = (float)($waitOptions["timeout_sec"] ?? 120.0);
        $pollSec = (float)($waitOptions["poll_interval_sec"] ?? 2.0);
        $deadline = microtime(true) + $timeoutSec;
        $last = [];
        while (microtime(true) < $deadline) {
            $status = $this->getStatus($batchId, $retry);
            $last = $status;
            $state = $status["status"] ?? "";
            $this->emitTelemetry("poll_iteration", ["batch_id" => $batchId, "status" => $state]);
            if ($state === "pushed" || $state === "failed") {
                $this->emitTelemetry("terminal_status", ["batch_id" => $batchId, "status" => $state]);
                return $status;
            }
            usleep((int)($pollSec * 1_000_000));
        }
        throw new TimeoutError("wait_until_complete timeout", ["batch_id" => $batchId, "last_status" => $last]);
    }

    private function request(string $method, string $path, array $headers, ?array $jsonBody, array $retry): array
    {
        $url = $this->baseUrl . $path;
        $allHeaders = array_merge([
            "Accept" => "application/json",
            "User-Agent" => "seallayer-php/0.1.0",
        ], $headers);
        if ($jsonBody !== null) {
            $allHeaders["Content-Type"] = "application/json";
        }
        $attempt = 0;
        while (true) {
            $attempt++;
            $start = microtime(true);
            $this->emitTelemetry("request_start", ["method" => $method, "path" => $path, "attempt" => $attempt]);
            try {
                $resp = $this->transport->request($method, $url, [
                    "headers" => $allHeaders,
                    "json_body" => $jsonBody,
                    "timeout_sec" => $this->timeoutSec,
                ]);
            } catch (\Throwable $e) {
                if ($attempt <= $retry["max_retries"]) {
                    $delay = $this->retryDelay($attempt, $retry);
                    $this->emitTelemetry("retry_scheduled", ["path" => $path, "attempt" => $attempt, "delay_sec" => $delay]);
                    usleep((int)($delay * 1_000_000));
                    continue;
                }
                throw new NetworkError($e->getMessage(), ["method" => $method, "path" => $path]);
            }

            $this->emitTelemetry("request_end", [
                "method" => $method,
                "path" => $path,
                "attempt" => $attempt,
                "status_code" => $resp["status_code"],
                "latency_ms" => (int)((microtime(true) - $start) * 1000),
            ]);

            if (in_array($resp["status_code"], $retry["retry_on_status"], true) && $attempt <= $retry["max_retries"]) {
                $delay = $this->retryDelay($attempt, $retry);
                $this->emitTelemetry("retry_scheduled", [
                    "path" => $path,
                    "attempt" => $attempt,
                    "delay_sec" => $delay,
                    "status_code" => $resp["status_code"],
                ]);
                usleep((int)($delay * 1_000_000));
                continue;
            }
            return $resp;
        }
    }

    private function mergeRetry(array $retry): array
    {
        return array_merge([
            "max_retries" => 3,
            "base_delay_sec" => 1.0,
            "max_delay_sec" => 4.0,
            "jitter" => true,
            "retry_on_status" => [503],
        ], $retry);
    }

    private function retryDelay(int $attempt, array $retry): float
    {
        $delay = min((float)$retry["max_delay_sec"], (float)$retry["base_delay_sec"] * (2 ** max(0, $attempt - 1)));
        if (!empty($retry["jitter"])) {
            $delay *= 0.8 + (mt_rand() / mt_getrandmax()) * 0.4;
        }
        return $delay;
    }

    private function validateHash(string $hash): void
    {
        if (!preg_match('/^[0-9a-f]{64}$/', $hash)) {
            throw new ValidationError("content_hash must be 64 lowercase hex chars");
        }
    }

    private function raiseApiError(array $resp): void
    {
        $payload = $resp["json_data"] ?? [];
        $reason = $payload["reason_code"] ?? null;
        $message = $payload["error"] ?? ("http " . ($resp["status_code"] ?? 0));
        $ctx = ["status_code" => $resp["status_code"] ?? null, "reason_code" => $reason, "payload" => $payload];
        if (($resp["status_code"] ?? 0) === 503 || $reason === "queue_full") {
            throw new QueueFullError($message, $ctx);
        }
        if (($resp["status_code"] ?? 0) === 409 || $reason === "idempotency_conflict") {
            throw new IdempotencyConflictError($message, $ctx);
        }
        if (($resp["status_code"] ?? 0) === 400 || in_array($reason, ["invalid_json", "invalid_hash", "batch_id_required"], true)) {
            throw new ValidationError($message, $ctx);
        }
        throw new ApiError($message, $ctx);
    }

    private function emitTelemetry(string $name, array $payload): void
    {
        if (is_callable($this->telemetry)) {
            ($this->telemetry)($name, $payload);
        }
    }

    private function uuidv4(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}

