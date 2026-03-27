# SealLayer SDK Error Mapping (v1 MVP)

All SDKs should map backend and network failures to stable, typed errors.

## Error Types

- `SealLayerError` (base class)
- `ValidationError`
- `NetworkError`
- `TimeoutError`
- `ApiError`
- `QueueFullError` (`503`, `reason_code=queue_full`)
- `IdempotencyConflictError` (`409`, `reason_code=idempotency_conflict`)
- `BatchFailedError` (`status=failed`)

## Backend `reason_code` Mapping

From API payload fields (`error`, `reason_code`, `retryable`, `status`):

- `invalid_json` -> `ValidationError`
- `invalid_hash` -> `ValidationError`
- `batch_id_required` -> `ValidationError`
- `queue_full` -> `QueueFullError`
- `idempotency_conflict` -> `IdempotencyConflictError`
- `batch_not_found` -> `ApiError`
- `failed` or status `failed` -> `BatchFailedError`
- unknown reason -> `ApiError`

## Retry Eligibility

Retryable by default:

- transport/network timeout
- connection reset / DNS temporary failures
- HTTP `503`

Not retryable by default:

- HTTP `400`
- HTTP `409`
- explicit validation errors

Optional retry:

- HTTP `429` if policy enables it.

## Error Payload Fields

Each typed error should carry context:

- `message`
- `status_code?`
- `reason_code?`
- `retryable?`
- `request_id?` (from `X-Request-ID` if available)
- `batch_id?`
- `payload?` (raw parsed JSON)

## Timeout Semantics

- `wait_until_complete` exceeding timeout must raise `TimeoutError`.
- Include `batch_id` and last seen status payload.

## Logging Recommendations

When logging errors, avoid full signatures or sensitive data.
Use:

- hash prefix only (e.g. first 12 chars)
- batch id
- reason code
- request id

