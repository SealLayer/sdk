from __future__ import annotations

import json
from dataclasses import dataclass
from typing import Callable

import requests


@dataclass
class TransportResponse:
    status_code: int
    json_data: dict
    headers: dict


class HttpTransport:
    def request(
        self,
        method: str,
        url: str,
        *,
        headers: dict | None = None,
        json_body: dict | None = None,
        timeout_sec: float = 10.0,
    ) -> TransportResponse:
        resp = requests.request(method, url, headers=headers, json=json_body, timeout=timeout_sec)
        data = {}
        if resp.content:
            try:
                data = resp.json()
            except json.JSONDecodeError:
                data = {}
        return TransportResponse(status_code=resp.status_code, json_data=data, headers=dict(resp.headers))


class MockTransport:
    """Scenario-driven fake transport for unit tests."""

    def __init__(self, handler: Callable[[str, str, dict | None], TransportResponse]):
        self._handler = handler

    def request(
        self,
        method: str,
        url: str,
        *,
        headers: dict | None = None,
        json_body: dict | None = None,
        timeout_sec: float = 10.0,
    ) -> TransportResponse:
        del headers, timeout_sec
        return self._handler(method, url, json_body)

