# SealLayer Python SDK

Reference implementation for the SealLayer SDK contract.

## Install

```bash
pip install -e .
```

## Quick Start

```python
from seallayer import SealLayerClient

client = SealLayerClient("https://api.seallayer.com")
result = client.seal_file("document.pdf", wait=True)
print(result["status"], result.get("receipt"))
```

## Features

- auto SHA-256 for file/text
- optional wait/polling for `202` responses
- retry policy for transient errors and queue full
- optional logger + telemetry hooks
- pluggable transport for tests (`MockTransport`)

