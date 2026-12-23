/** Minimal HTTP request/response abstractions for the MCP transport. */

export class HttpRequest {
  constructor({ method, path, headers, body, ip, secure }) {
    this.method = method.toUpperCase();
    this.path = path;
    // Normalize header names to lowercase (as node:http does).
    this.headers = {};
    if (headers && typeof headers === 'object') {
      for (const [name, value] of Object.entries(headers)) {
        this.headers[name.toLowerCase()] = value;
      }
    }
    this.body = body;
    this.ip = ip ?? null;
    this.secure = secure ?? false;
  }

  header(name, fallback = null) {
    const value = this.headers[name.toLowerCase()];
    return value === undefined ? fallback : value;
  }

  /** Path relative to a base path ('/x/y' with base '/x' -> '/y'). */
  pathRelativeTo(basePath) {
    const base = '/' + String(basePath ?? '/').replace(/^\/+|\/+$/g, '');
    if (base === '/') return this.path;
    if (this.path === base) return '/';
    if (this.path.startsWith(base + '/')) return this.path.slice(base.length);
    return this.path;
  }

  static fromNode(req, body, { trustProxy = false } = {}) {
    const headers = {};
    for (const [name, value] of Object.entries(req.headers)) {
      headers[name.toLowerCase()] = Array.isArray(value) ? value.join(', ') : String(value);
    }
    let ip = req.socket?.remoteAddress ?? null;
    if (trustProxy && headers['x-forwarded-for']) {
      const first = headers['x-forwarded-for'].split(',')[0].trim();
      if (/^[0-9a-fA-F.:]+$/.test(first)) ip = first;
    }
    const xfProto = headers['x-forwarded-proto'];
    const secure = req.socket?.encrypted === true
      || (trustProxy && xfProto !== undefined && xfProto.split(',')[0].trim().toLowerCase() === 'https');
    return new HttpRequest({
      method: req.method ?? 'GET',
      path: req.url ?? '/',
      headers,
      body,
      ip,
      secure,
    });
  }
}

export class HttpResponse {
  constructor(status, body, headers = {}) {
    this.status = status;
    this.body = body; // string | Buffer | null
    this.headers = { ...headers };
  }

  withHeader(name, value) {
    this.headers[name] = value;
    return this;
  }

  static json(payload, status = 200, headers = {}) {
    return new HttpResponse(status, JSON.stringify(payload), {
      'Content-Type': 'application/json; charset=utf-8',
      ...headers,
    });
  }

  static empty(status = 204, headers = {}) {
    return new HttpResponse(status, null, headers);
  }

  static html(html, status = 200, headers = {}) {
    return new HttpResponse(status, html, {
      'Content-Type': 'text/html; charset=utf-8',
      ...headers,
    });
  }

  send(res) {
    res.writeHead(this.status, this.headers);
    if (this.body === null || this.body === undefined) {
      res.end();
    } else {
      res.end(this.body);
    }
  }
}
