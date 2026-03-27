import { SealLayerClient } from "../node/src/index.js";

const logger = (level, message, context) => {
  console.log(`[${level}] ${message}`, context);
};

const telemetry = (eventName, payload) => {
  console.log(`[telemetry] ${eventName}`, payload);
};

const client = new SealLayerClient("http://localhost:8080", { logger, telemetry });
const result = await client.sealFile("document.pdf", { wait: true });
console.log(result);

