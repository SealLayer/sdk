<?php
require __DIR__ . "/../php/src/Errors.php";
require __DIR__ . "/../php/src/Transport.php";
require __DIR__ . "/../php/src/SealLayerClient.php";

use SealLayer\SealLayerClient;

$logger = function ($level, $message, $context) {
    echo "[" . $level . "] " . $message . " " . json_encode($context) . PHP_EOL;
};

$telemetry = function ($event, $payload) {
    echo "[telemetry] " . $event . " " . json_encode($payload) . PHP_EOL;
};

$client = new SealLayerClient("http://localhost:8080", null, $logger, $telemetry);
$result = $client->sealFile("document.pdf", ["wait" => true]);
print_r($result);

