<?php

require __DIR__ . "/../src/Errors.php";
require __DIR__ . "/../src/Transport.php";
require __DIR__ . "/../src/SealLayerClient.php";

use SealLayer\MockTransport;
use SealLayer\SealLayerClient;

$statusCalls = 0;
$transport = new MockTransport(function ($method, $url, $body) use (&$statusCalls) {
    if ($method === "POST" && str_ends_with($url, "/v1/seal")) {
        return [
            "status_code" => 202,
            "json_data" => ["batch_id" => "B1", "status_url" => "/v1/status/B1", "reason_code" => "processing"],
            "headers" => [],
        ];
    }
    if ($method === "GET" && str_ends_with($url, "/v1/status/B1")) {
        $statusCalls++;
        if ($statusCalls === 1) {
            return ["status_code" => 200, "json_data" => ["batch_id" => "B1", "status" => "queued"], "headers" => []];
        }
        return ["status_code" => 200, "json_data" => ["batch_id" => "B1", "status" => "pushed"], "headers" => []];
    }
    throw new Exception("unexpected call: " . $method . " " . $url);
});

$client = new SealLayerClient("http://mock", $transport);
$out = $client->sealHash("0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef", [
    "wait" => true,
    "wait_options" => ["timeout_sec" => 5, "poll_interval_sec" => 0.001],
]);
if (($out["status"] ?? "") !== "pushed") {
    fwrite(STDERR, "mock transport test failed\n");
    exit(1);
}
echo "ok\n";

