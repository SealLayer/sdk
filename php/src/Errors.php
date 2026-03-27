<?php

namespace SealLayer;

class SealLayerError extends \Exception
{
    public array $context;

    public function __construct(string $message, array $context = [])
    {
        parent::__construct($message);
        $this->context = $context;
    }
}

class ValidationError extends SealLayerError {}
class NetworkError extends SealLayerError {}
class TimeoutError extends SealLayerError {}
class ApiError extends SealLayerError {}
class QueueFullError extends ApiError {}
class IdempotencyConflictError extends ApiError {}
class BatchFailedError extends ApiError {}

