# Telemetry and Mocking Guide

## Telemetry Hook

All SDKs support an optional telemetry callback.

Recommended events:

- `request_start`
- `request_end`
- `retry_scheduled`
- `poll_iteration`
- `terminal_status`

Recommended payload fields:

- `method`, `path`, `status_code`
- `latency_ms`
- `attempt`
- `batch_id`
- `reason_code`

## Logger Hook

Optional logger callback shape:

- `level`: `debug | info | warn | error`
- `message`: concise event message
- `context`: structured metadata

Avoid logging full signatures or secrets.
Log hash prefixes and batch ids instead.

## Mock Transport

Each SDK supports transport injection:

- Python: `MockTransport(handler)`
- Node: `new MockTransport(async handler)`
- PHP: `new MockTransport(fn(...) => [...])`

Use mock transport to test:

1. immediate `200` receipt
2. `202` accepted then `pushed`
3. `failed` status
4. retry on `503`
5. timeout behavior

