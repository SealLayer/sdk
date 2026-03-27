export class HttpTransport {
  async request(method, url, { headers = {}, jsonBody, timeoutMs = 10000 } = {}) {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), timeoutMs);
    try {
      const res = await fetch(url, {
        method,
        headers,
        body: jsonBody ? JSON.stringify(jsonBody) : undefined,
        signal: controller.signal,
      });
      let jsonData = {};
      const text = await res.text();
      if (text) {
        try {
          jsonData = JSON.parse(text);
        } catch {
          jsonData = {};
        }
      }
      return { statusCode: res.status, jsonData, headers: Object.fromEntries(res.headers.entries()) };
    } finally {
      clearTimeout(timer);
    }
  }
}

export class MockTransport {
  constructor(handler) {
    this.handler = handler;
  }

  async request(method, url, { jsonBody } = {}) {
    return await this.handler(method, url, jsonBody);
  }
}

