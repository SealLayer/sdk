# SealLayer Node SDK

Node.js implementation of the shared SealLayer SDK contract.

```js
import { SealLayerClient } from "@seallayer/sdk-node";

const client = new SealLayerClient("https://api.seallayer.com");
const result = await client.sealFile("document.pdf", { wait: true });
console.log(result.status, result.receipt);
```

