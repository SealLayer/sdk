# SealLayer SDK Contract (v1 MVP)

This contract defines the shared behavior for Python, Node.js, and PHP SDKs.
All SDKs must keep method names, response semantics, and error mapping aligned.

## API Base

- Default base URL: `http://localhost:8080`
- Configurable by constructor and environment override.

## Core Methods

- `health() -> { ok: boolean }`
- `config_public() -> PublicConfigResponse`
- `seal_hash(content_hash: string, options?: SealOptions) -> SealResult`
- `seal_file(path: string, options?: SealOptions) -> SealResult`
- `seal_text(text: string, options?: SealOptions) -> SealResult`
- `get_status(batch_id: string) -> StatusResponse`
- `wait_until_complete(batch_id: string, options?: WaitOptions) -> WaitResult`

## Common Options

### SealOptions

- `idempotency_key?: string`
- `wait?: boolean` (default false)
- `wait_timeout_sec?: number` (default 120)
- `poll_interval_sec?: number` (default 2)
- `retry?: RetryPolicy`

### WaitOptions

- `timeout_sec?: number` (default 120)
- `poll_interval_sec?: number` (default 2)
- `retry?: RetryPolicy`

### RetryPolicy

- `max_retries: number` (default 3)
- `base_delay_sec: number` (default 1)
- `max_delay_sec: number` (default 4)
- `jitter: boolean` (default true)
- `retry_on_status: number[]` (default `[503]`)

## Seal Flow Behavior

1. `seal_hash` validates hash format before network call:
   - exactly 64 characters
   - lowercase hex only
2. SDK sends `POST /v1/seal`.
3. If response is `200` and includes `receipt`, return `SealResult` with terminal status.
4. If response is `202` and includes `batch_id`:
   - if `wait=false`: return pending result with `batch_id` and `status_url`
   - if `wait=true`: call `wait_until_complete(batch_id)` and return final result
5. For transient network errors and retryable status codes, retry per policy.

## seal_file Behavior

- Hash file bytes with SHA-256 using stream/chunked read.
- Use resulting digest in `seal_hash`.

## seal_text Behavior

- Normalize input as `text.trim()`.
- Reject empty text after trim.
- UTF-8 encode normalized text, hash SHA-256.
- Use resulting digest in `seal_hash`.

## wait_until_complete Behavior

- Poll `GET /v1/status/{batch_id}` until terminal state:
  - success: `status == "pushed"`
  - failure: `status == "failed"`
- On timeout, raise timeout error with batch id context.
- Preserve latest response payload in the raised error when possible.

## Logger & Telemetry

SDK must support optional hooks:

- `logger(level, message, context)` where level is `debug|info|warn|error`
- `telemetry(event_name, payload)`

Required telemetry events:

- `request_start`
- `request_end`
- `retry_scheduled`
- `poll_iteration`
- `terminal_status`

Recommended telemetry payload fields:

- `path`, `method`, `status_code`, `latency_ms`
- `attempt`, `retry_delay_ms`
- `batch_id`, `reason_code`, `request_id`

## Transport Abstraction (Mocking)

Each SDK must isolate HTTP I/O behind a transport interface so tests can inject mock responses:

- Python: protocol/class with `request(method, path, ...)`
- Node: transport object with async `request()`
- PHP: interface with `request(...)`

Mock transport must support canned scenarios without real HTTP calls.

## User-Agent

SDK must send a user-agent header:

- Python: `seallayer-python/<version>`
- Node: `seallayer-node/<version>`
- PHP: `seallayer-php/<version>`

