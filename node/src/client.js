import crypto from "node:crypto";
import fs from "node:fs";
import { HttpTransport } from "./transports.js";
import {
  ApiError,
  BatchFailedError,
  IdempotencyConflictError,
  NetworkError,
  QueueFullError,
  TimeoutError,
  ValidationError,
} from "./errors.js";

const DEFAULT_RETRY = {
  maxRetries: 3,
  baseDelaySec: 1,
  maxDelaySec: 4,
  jitter: true,
  retryOnStatus: [503],
};

const DEFAULT_WAIT = {
  timeoutSec: 120,
  pollIntervalSec: 2,
};

export class SealLayerClient {
  constructor(baseUrl, { transport, logger, telemetry, timeoutMs = 10000 } = {}) {
    this.baseUrl = baseUrl.replace(/\/$/, "");
    this.transport = transport || new HttpTransport();
    this.logger = logger;
    this.telemetry = telemetry;
    this.timeoutMs = timeoutMs;
    this.userAgent = "seallayer-node/0.1.0";
  }

  async health() {
    const res = await this.#request("GET", "/healthz", { retry: { ...DEFAULT_RETRY, maxRetries: 0 } });
    return res.jsonData;
  }

  async configPublic() {
    const res = await this.#request("GET", "/v1/config/public", { retry: { ...DEFAULT_RETRY, maxRetries: 0 } });
    return res.jsonData;
  }

  async sealHash(contentHash, options = {}) {
    this.#validateHash(contentHash);
    const retry = { ...DEFAULT_RETRY, ...(options.retry || {}) };
    const wait = options.wait === true;
    const waitOptions = { ...DEFAULT_WAIT, ...(options.waitOptions || {}) };
    const idempotencyKey = options.idempotencyKey || crypto.randomUUID();

    const res = await this.#request("POST", "/v1/seal", {
      headers: { "Idempotency-Key": idempotencyKey },
      jsonBody: { content_hash: contentHash },
      retry,
    });

    if (res.statusCode === 200) return { status: "pushed", ...res.jsonData };
    if (res.statusCode === 202) {
      if (!wait) return { status: "processing", ...res.jsonData };
      const batchId = res.jsonData?.batch_id;
      if (!batchId) throw new ApiError("missing batch_id in 202 response", { payload: res.jsonData });
      const terminal = await this.waitUntilComplete(batchId, { waitOptions, retry });
      if (terminal.status === "pushed") return { ...res.jsonData, ...terminal };
      throw new BatchFailedError("batch failed", { payload: terminal });
    }
    this.#raiseApiError(res);
  }

  async sealFile(path, options = {}) {
    const digest = await hashFile(path);
    return await this.sealHash(digest, options);
  }

  async sealText(text, options = {}) {
    const normalized = String(text ?? "").trim();
    if (!normalized) throw new ValidationError("text cannot be empty after trim");
    const digest = crypto.createHash("sha256").update(Buffer.from(normalized, "utf-8")).digest("hex");
    return await this.sealHash(digest, options);
  }

  async getStatus(batchId, { retry } = {}) {
    if (!batchId) throw new ValidationError("batch_id required");
    const policy = { ...DEFAULT_RETRY, maxRetries: 0, ...(retry || {}) };
    const res = await this.#request("GET", `/v1/status/${batchId}`, { retry: policy });
    if (res.statusCode === 200 || res.statusCode === 404) return res.jsonData;
    this.#raiseApiError(res);
  }

  async waitUntilComplete(batchId, { waitOptions, retry } = {}) {
    const wait = { ...DEFAULT_WAIT, ...(waitOptions || {}) };
    const policy = { ...DEFAULT_RETRY, ...(retry || {}) };
    const deadline = Date.now() + wait.timeoutSec * 1000;
    let last = {};
    while (Date.now() < deadline) {
      const st = await this.getStatus(batchId, { retry: policy });
      last = st;
      this.#emitTelemetry("poll_iteration", { batch_id: batchId, status: st.status });
      if (st.status === "pushed" || st.status === "failed") {
        this.#emitTelemetry("terminal_status", { batch_id: batchId, status: st.status });
        return st;
      }
      await sleep(wait.pollIntervalSec * 1000);
    }
    throw new TimeoutError("wait_until_complete timeout", { batch_id: batchId, last_status: last });
  }

  async #request(method, path, { headers = {}, jsonBody, retry }) {
    const url = `${this.baseUrl}${path}`;
    const hdrs = { Accept: "application/json", "User-Agent": this.userAgent, ...headers };
    if (jsonBody) hdrs["Content-Type"] = "application/json";

    let attempt = 0;
    while (true) {
      attempt += 1;
      const started = Date.now();
      this.#emitTelemetry("request_start", { method, path, attempt });
      try {
        const res = await this.transport.request(method, url, {
          headers: hdrs,
          jsonBody,
          timeoutMs: this.timeoutMs,
        });
        this.#emitTelemetry("request_end", {
          method,
          path,
          attempt,
          status_code: res.statusCode,
          latency_ms: Date.now() - started,
        });
        if (retry.retryOnStatus.includes(res.statusCode) && attempt <= retry.maxRetries) {
          const delay = retryDelay(attempt, retry);
          this.#emitTelemetry("retry_scheduled", { path, attempt, delay_sec: delay, status_code: res.statusCode });
          await sleep(delay * 1000);
          continue;
        }
        return res;
      } catch (err) {
        if (attempt <= retry.maxRetries) {
          const delay = retryDelay(attempt, retry);
          this.#log("warn", "network retry scheduled", { path, attempt, delay });
          this.#emitTelemetry("retry_scheduled", { path, attempt, delay_sec: delay });
          await sleep(delay * 1000);
          continue;
        }
        throw new NetworkError(String(err), { method, path });
      }
    }
  }

  #raiseApiError(res) {
    const payload = res.jsonData || {};
    const reason = payload.reason_code;
    const message = payload.error || `http ${res.statusCode}`;
    const context = { status_code: res.statusCode, reason_code: reason, payload };
    if (res.statusCode === 503 || reason === "queue_full") throw new QueueFullError(message, context);
    if (res.statusCode === 409 || reason === "idempotency_conflict") throw new IdempotencyConflictError(message, context);
    if (res.statusCode === 400 || ["invalid_json", "invalid_hash", "batch_id_required"].includes(reason)) {
      throw new ValidationError(message, context);
    }
    throw new ApiError(message, context);
  }

  #validateHash(contentHash) {
    if (!/^[0-9a-f]{64}$/.test(contentHash)) {
      throw new ValidationError("content_hash must be 64 lowercase hex chars");
    }
  }

  #log(level, message, context = {}) {
    if (typeof this.logger === "function") this.logger(level, message, context);
  }

  #emitTelemetry(eventName, payload = {}) {
    if (typeof this.telemetry === "function") this.telemetry(eventName, payload);
  }
}

function retryDelay(attempt, retry) {
  let delay = Math.min(retry.maxDelaySec, retry.baseDelaySec * 2 ** Math.max(0, attempt - 1));
  if (retry.jitter) delay *= 0.8 + Math.random() * 0.4;
  return delay;
}

function sleep(ms) {
  return new Promise((r) => setTimeout(r, ms));
}

function hashFile(path) {
  return new Promise((resolve, reject) => {
    const sha = crypto.createHash("sha256");
    const stream = fs.createReadStream(path);
    stream.on("data", (chunk) => sha.update(chunk));
    stream.on("error", reject);
    stream.on("end", () => resolve(sha.digest("hex")));
  });
}

