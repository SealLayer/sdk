export class SealLayerError extends Error {
  constructor(message, context = {}) {
    super(message);
    this.name = this.constructor.name;
    this.context = context;
  }
}

export class ValidationError extends SealLayerError {}
export class NetworkError extends SealLayerError {}
export class TimeoutError extends SealLayerError {}
export class ApiError extends SealLayerError {}
export class QueueFullError extends ApiError {}
export class IdempotencyConflictError extends ApiError {}
export class BatchFailedError extends ApiError {}

