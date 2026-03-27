from __future__ import annotations

import hashlib
import os
import random
import time
import uuid
from dataclasses import dataclass, field
from typing import Callable

from .errors import (
    ApiError,
    BatchFailedError,
    IdempotencyConflictError,
    NetworkError,
    QueueFullError,
    TimeoutError,
    ValidationError,
)
from .transports import HttpTransport, TransportResponse


LoggerFn = Callable[[str, str, dict], None]
TelemetryFn = Callable[[str, dict], None]


@dataclass
class RetryPolicy:
    max_retries: int = 3
    base_delay_sec: float = 1.0
    max_delay_sec: float = 4.0
    jitter: bool = True
    retry_on_status: tuple[int, ...] = (503,)


@dataclass
class WaitOptions:
    timeout_sec: float = 120.0
    poll_interval_sec: float = 2.0


@dataclass
class SealOptions:
    idempotency_key: str | None = None
    wait: bool = False
    wait_options: WaitOptions = field(default_factory=WaitOptions)
    retry: RetryPolicy = field(default_factory=RetryPolicy)


class SealLayerClient:
    def __init__(
        self,
        base_url: str,
        *,
        transport: HttpTransport | None = None,
        logger: LoggerFn | None = None,
        telemetry: TelemetryFn | None = None,
        timeout_sec: float = 10.0,
    ):
        self.base_url = base_url.rstrip("/")
        self.transport = transport or HttpTransport()
        self.logger = logger
        self.telemetry = telemetry
        self.timeout_sec = timeout_sec
        self.user_agent = "seallayer-python/0.1.0"

    def health(self) -> dict:
        return self._request("GET", "/healthz", retry=RetryPolicy(max_retries=0)).json_data

    def config_public(self) -> dict:
        return self._request("GET", "/v1/config/public", retry=RetryPolicy(max_retries=0)).json_data

    def seal_hash(self, content_hash: str, options: SealOptions | None = None) -> dict:
        options = options or SealOptions()
        self._validate_hash(content_hash)
        idem_key = options.idempotency_key or str(uuid.uuid4())
        response = self._request(
            "POST",
            "/v1/seal",
            headers={"Idempotency-Key": idem_key},
            json_body={"content_hash": content_hash},
            retry=options.retry,
        )
        payload = response.json_data
        if response.status_code == 200:
            return {"status": "pushed", **payload}
        if response.status_code == 202:
            if options.wait:
                batch_id = payload.get("batch_id", "")
                if not batch_id:
                    raise ApiError("missing batch_id in 202 response", context={"payload": payload})
                final = self.wait_until_complete(batch_id, options.wait_options, options.retry)
                if final.get("status") == "pushed":
                    return {**payload, **final}
                raise BatchFailedError("batch failed", context={"payload": final})
            return {"status": "processing", **payload}
        self._raise_api_error(response)
        raise ApiError("unexpected seal response")

    def seal_file(self, path: str, options: SealOptions | None = None) -> dict:
        sha = hashlib.sha256()
        with open(path, "rb") as f:
            for chunk in iter(lambda: f.read(1024 * 1024), b""):
                sha.update(chunk)
        return self.seal_hash(sha.hexdigest(), options)

    def seal_text(self, text: str, options: SealOptions | None = None) -> dict:
        normalized = text.strip()
        if not normalized:
            raise ValidationError("text cannot be empty after trim")
        digest = hashlib.sha256(normalized.encode("utf-8")).hexdigest()
        return self.seal_hash(digest, options)

    def get_status(self, batch_id: str, retry: RetryPolicy | None = None) -> dict:
        if not batch_id:
            raise ValidationError("batch_id required")
        response = self._request("GET", f"/v1/status/{batch_id}", retry=retry or RetryPolicy(max_retries=0))
        if response.status_code in (200, 404):
            return response.json_data
        self._raise_api_error(response)
        raise ApiError("unexpected status response")

    def wait_until_complete(
        self,
        batch_id: str,
        wait: WaitOptions | None = None,
        retry: RetryPolicy | None = None,
    ) -> dict:
        wait = wait or WaitOptions()
        retry = retry or RetryPolicy()
        deadline = time.time() + wait.timeout_sec
        last = {}
        while time.time() < deadline:
            st = self.get_status(batch_id, retry)
            last = st
            status = st.get("status")
            self._emit_telemetry("poll_iteration", {"batch_id": batch_id, "status": status})
            if status in ("pushed", "failed"):
                self._emit_telemetry("terminal_status", {"batch_id": batch_id, "status": status})
                return st
            time.sleep(wait.poll_interval_sec)
        raise TimeoutError("wait_until_complete timeout", context={"batch_id": batch_id, "last_status": last})

    def _request(
        self,
        method: str,
        path: str,
        *,
        headers: dict | None = None,
        json_body: dict | None = None,
        retry: RetryPolicy,
    ) -> TransportResponse:
        url = f"{self.base_url}{path}"
        hdrs = {"Accept": "application/json", "User-Agent": self.user_agent}
        if headers:
            hdrs.update(headers)
        if json_body is not None:
            hdrs["Content-Type"] = "application/json"

        attempt = 0
        while True:
            attempt += 1
            t0 = time.time()
            self._emit_telemetry("request_start", {"method": method, "path": path, "attempt": attempt})
            try:
                resp = self.transport.request(
                    method,
                    url,
                    headers=hdrs,
                    json_body=json_body,
                    timeout_sec=self.timeout_sec,
                )
            except Exception as exc:  # noqa: BLE001
                if attempt <= retry.max_retries:
                    delay = self._retry_delay(attempt, retry)
                    self._log("warn", "network retry scheduled", {"path": path, "attempt": attempt, "delay": delay})
                    self._emit_telemetry("retry_scheduled", {"path": path, "attempt": attempt, "delay_sec": delay})
                    time.sleep(delay)
                    continue
                raise NetworkError(str(exc), context={"method": method, "path": path}) from exc

            latency = int((time.time() - t0) * 1000)
            self._emit_telemetry(
                "request_end",
                {"method": method, "path": path, "attempt": attempt, "status_code": resp.status_code, "latency_ms": latency},
            )

            if resp.status_code in retry.retry_on_status and attempt <= retry.max_retries:
                delay = self._retry_delay(attempt, retry)
                self._log("warn", "status retry scheduled", {"status": resp.status_code, "path": path, "delay": delay})
                self._emit_telemetry("retry_scheduled", {"path": path, "attempt": attempt, "delay_sec": delay, "status_code": resp.status_code})
                time.sleep(delay)
                continue
            return resp

    def _retry_delay(self, attempt: int, policy: RetryPolicy) -> float:
        delay = min(policy.max_delay_sec, policy.base_delay_sec * (2 ** max(0, attempt - 1)))
        if policy.jitter:
            delay *= 0.8 + random.random() * 0.4
        return delay

    def _raise_api_error(self, response: TransportResponse) -> None:
        payload = response.json_data or {}
        reason = payload.get("reason_code")
        msg = payload.get("error") or f"http {response.status_code}"
        ctx = {"status_code": response.status_code, "reason_code": reason, "payload": payload}
        if response.status_code == 503 or reason == "queue_full":
            raise QueueFullError(msg, context=ctx)
        if response.status_code == 409 or reason == "idempotency_conflict":
            raise IdempotencyConflictError(msg, context=ctx)
        if response.status_code == 400 or reason in ("invalid_json", "invalid_hash", "batch_id_required"):
            raise ValidationError(msg, context=ctx)
        raise ApiError(msg, context=ctx)

    @staticmethod
    def _validate_hash(content_hash: str) -> None:
        if len(content_hash) != 64 or any(c not in "0123456789abcdef" for c in content_hash):
            raise ValidationError("content_hash must be 64 lowercase hex chars")

    def _log(self, level: str, message: str, context: dict) -> None:
        if self.logger:
            self.logger(level, message, context)

    def _emit_telemetry(self, event_name: str, payload: dict) -> None:
        if self.telemetry:
            self.telemetry(event_name, payload)

