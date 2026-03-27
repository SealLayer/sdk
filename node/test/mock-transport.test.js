import test from "node:test";
import assert from "node:assert/strict";
import { MockTransport, SealLayerClient } from "../src/index.js";

test("accepted then pushed flow with mock transport", async () => {
  let statusCalls = 0;
  const transport = new MockTransport(async (method, url) => {
    if (method === "POST" && url.endsWith("/v1/seal")) {
      return {
        statusCode: 202,
        jsonData: { batch_id: "B1", status_url: "/v1/status/B1", reason_code: "processing" },
        headers: {},
      };
    }
    if (method === "GET" && url.endsWith("/v1/status/B1")) {
      statusCalls++;
      if (statusCalls === 1) {
        return { statusCode: 200, jsonData: { batch_id: "B1", status: "queued" }, headers: {} };
      }
      return { statusCode: 200, jsonData: { batch_id: "B1", status: "pushed" }, headers: {} };
    }
    throw new Error(`unexpected call: ${method} ${url}`);
  });

  const client = new SealLayerClient("http://mock", { transport });
  const out = await client.sealHash(
    "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef",
    { wait: true, waitOptions: { timeoutSec: 5, pollIntervalSec: 0.001 } },
  );
  assert.equal(out.status, "pushed");
});

