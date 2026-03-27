class SealLayerError(Exception):
    """Base error for SealLayer SDK."""

    def __init__(self, message: str, *, context: dict | None = None):
        super().__init__(message)
        self.context = context or {}


class ValidationError(SealLayerError):
    pass


class NetworkError(SealLayerError):
    pass


class TimeoutError(SealLayerError):
    pass


class ApiError(SealLayerError):
    pass


class QueueFullError(ApiError):
    pass


class IdempotencyConflictError(ApiError):
    pass


class BatchFailedError(ApiError):
    pass

