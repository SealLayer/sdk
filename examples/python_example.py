from seallayer import SealLayerClient, SealOptions


def logger(level: str, message: str, context: dict) -> None:
    print(f"[{level}] {message} {context}")


def telemetry(event_name: str, payload: dict) -> None:
    print(f"[telemetry] {event_name} {payload}")


client = SealLayerClient(
    "http://localhost:8080",
    logger=logger,
    telemetry=telemetry,
)

result = client.seal_file("document.pdf", SealOptions(wait=True))
print(result)

