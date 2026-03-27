from seallayer import MockTransport, SealLayerClient, SealOptions
from seallayer.transports import TransportResponse


def test_wait_until_pushed_with_mock():
    calls = {"count": 0}

    def handler(method: str, url: str, body):
        if method == "POST" and url.endswith("/v1/seal"):
            return TransportResponse(
                status_code=202,
                json_data={"batch_id": "B1", "status_url": "/v1/status/B1", "reason_code": "processing"},
                headers={},
            )
        if method == "GET" and url.endswith("/v1/status/B1"):
            calls["count"] += 1
            if calls["count"] == 1:
                return TransportResponse(
                    status_code=200,
                    json_data={"batch_id": "B1", "status": "queued", "reason_code": "queued"},
                    headers={},
                )
            return TransportResponse(
                status_code=200,
                json_data={"batch_id": "B1", "status": "pushed", "reason_code": "pushed"},
                headers={},
            )
        raise AssertionError(f"unexpected call: {method} {url}")

    client = SealLayerClient("http://mock", transport=MockTransport(handler))
    out = client.seal_hash(
        "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef",
        SealOptions(wait=True),
    )
    assert out["status"] == "pushed"

