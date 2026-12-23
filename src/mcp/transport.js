/**
 * Streamable HTTP transport supporting both MCP eras on a single POST endpoint.
 *
 * Modern (2026-07-28): stateless, strict header/body validation
 * (MCP-Protocol-Version, Mcp-Method, Mcp-Name), HTTP 404 for unknown methods.
 * Legacy: initialize + Mcp-Session-Id sessions, DELETE termination, GET
 * refused with 405. Responses are always application/json (no SSE streams).
 */
import {
  PARSE_ERROR, INVALID_REQUEST, INVALID_PARAMS, HEADER_MISMATCH,
  UNSUPPORTED_PROTOCOL_VERSION, APP_UNAUTHORIZED, APP_FORBIDDEN, APP_RATE_LIMITED,
  APP_BAD_REQUEST, APP_NOT_FOUND, APP_METHOD_NOT_ALLOWED, APP_INTERNAL_ERROR,
  McpException, error as jsonRpcError, encode, safeId,
} from './jsonrpc.js';
import { MODERN_VERSION } from './server.js';
import { HttpResponse } from '../core/http.js';

const LEGACY_NAME_METHODS = ['resources/read', 'prompts/get'];

function randomTraceId() {
  const bytes = new Uint8Array(8);
  globalThis.crypto.getRandomValues(bytes);
  return [...bytes].map((b) => b.toString(16).padStart(2, '0')).join('');
}

function decodeBase64Name(value) {
  if (value.startsWith('=?base64?') && value.endsWith('?=')) {
    const encoded = value.slice(9, -2);
    let decoded;
    try {
      decoded = Buffer.from(encoded, 'base64').toString('utf8');
    } catch {
      return null;
    }
    if (Buffer.from(encoded, 'base64').length === 0 && encoded !== '') return null;
    if (!validUtf8(decoded)) return null;
    // Strict round-trip check to reject sloppy base64.
    const reencoded = Buffer.from(decoded, 'utf8').toString('base64').replace(/=+$/, '');
    if (reencoded !== encoded.replace(/=+$/, '')) return null;
    return decoded;
  }
  if (/[\x00-\x1f\x7f]/.test(value) || !validUtf8(value)) return null;
  return value;
}

function validUtf8(value) {
  try {
    const bytes = Buffer.from(value, 'utf8');
    return bytes.toString('utf8') === value;
  } catch {
    return false;
  }
}

export class StreamableHttpTransport {
  constructor(config, validator, authentication, rateLimiter, server, sessions, audit, logger) {
    this.config = config;
    this.validator = validator;
    this.authentication = authentication;
    this.rateLimiter = rateLimiter;
    this.server = server;
    this.sessions = sessions;
    this.audit = audit;
    this.logger = logger;
  }

  async handle(request) {
    const traceId = randomTraceId();
    try {
      this.validator.validate(request);
    } catch (err) {
      this.logger.warning('http.rejected', {
        status: err.status ?? (String(err.message).startsWith('Forbidden') ? 403 : 400),
        reason: err.message,
        ip: this.validator.clientIp(request),
      });
      this.audit.record('security.violation', { reason: err.message, ip: this.validator.clientIp(request) }, 'warning');
      const code = String(err.message).startsWith('Forbidden') ? APP_FORBIDDEN : APP_BAD_REQUEST;
      return this.finalize(this.errorResponse(err.status ?? (code === APP_FORBIDDEN ? 403 : 400), code, err.message), traceId);
    }

    let token;
    try {
      token = this.authentication.authenticate(request.header('authorization'));
    } catch (err) {
      const reason = (() => {
        if (request.header('authorization') === null || request.header('authorization') === '') return 'missing_authorization';
        if (!/^Bearer[ \t]+\S+$/i.test(String(request.header('authorization')).trim())) return 'malformed_authorization';
        const presented = String(request.header('authorization')).replace(/^Bearer[ \t]+/i, '');
        if (presented.length < 16 || presented.length > 512) return 'invalid_token_length';
        return 'invalid_token';
      })();
      this.audit.record('auth.failure', {
        reason,
        ip: this.validator.clientIp(request),
      }, 'warning');
      return this.finalize(this.errorResponse(401, APP_UNAUTHORIZED, err.message, null, null, {
        'WWW-Authenticate': 'Bearer realm="mcp", error="invalid_token"',
      }), traceId);
    }

    try {
      this.rateLimiter.consume(`token:${token.id}`);
    } catch (err) {
      return this.finalize(this.errorResponse(429, APP_RATE_LIMITED, err.message, null, null, {
        'Retry-After': String(err.retryAfter),
      }), traceId);
    }

    let response;
    switch (request.method) {
      case 'POST':
        response = await this.handlePost(request, token, traceId);
        break;
      case 'DELETE':
        response = await this.handleDelete(request, token);
        break;
      default:
        response = this.errorResponse(405, APP_METHOD_NOT_ALLOWED,
          'Method not allowed. MCP messages are sent with POST to this endpoint.', null, null, {
            Allow: 'POST, DELETE',
          });
    }
    return this.finalize(response, traceId);
  }

  finalize(response, traceId) {
    return response
      .withHeader('Cache-Control', 'no-store')
      .withHeader('X-Content-Type-Options', 'nosniff')
      .withHeader('X-Request-Id', traceId);
  }

  async handlePost(request, token, traceId) {
    try {
      const contentType = (request.header('content-type', '') ?? '').split(';')[0].trim().toLowerCase();
      if (contentType !== 'application/json') {
        return this.errorResponse(415, 1005, 'Unsupported Media Type: Content-Type must be application/json.');
      }
      const maxBytes = this.config.get('mcp.max_request_bytes');
      const declared = request.header('content-length');
      if (declared !== null && /^\d+$/.test(declared.trim()) && parseInt(declared.trim(), 10) > maxBytes) {
        return this.errorResponse(413, 1004, `Request body exceeds the ${maxBytes} byte limit.`);
      }
      if (Buffer.byteLength(request.body ?? '', 'utf8') > maxBytes) {
        return this.errorResponse(413, 1004, `Request body exceeds the ${maxBytes} byte limit.`);
      }

      const body = (request.body ?? '').trim();
      if (body === '') {
        return this.errorResponse(400, PARSE_ERROR, 'Parse error: empty request body.');
      }
      let message;
      try {
        message = JSON.parse(body);
      } catch {
        return this.errorResponse(400, PARSE_ERROR, 'Parse error: request body is not valid JSON.');
      }
      if (message === null || typeof message !== 'object' || Array.isArray(message)) {
        return this.errorResponse(400, INVALID_REQUEST, 'Invalid Request: body must be a single JSON-RPC object (batch requests are not supported).');
      }
      const method = message.method;
      if (message.jsonrpc !== '2.0' || typeof method !== 'string' || method === '') {
        return this.errorResponse(400, INVALID_REQUEST,
          'Invalid Request: "jsonrpc" must be "2.0" and "method" must be a non-empty string.',
          null, safeId(message.id));
      }
      const hasId = 'id' in message;
      let id = null;
      if (hasId) {
        id = safeId(message.id);
        if (id === null) {
          return this.errorResponse(400, INVALID_REQUEST, 'Invalid Request: "id" must be a string or integer.');
        }
      }

      // Locate per-request _meta (object params only).
      let params = null;
      if ('params' in message && message.params !== null && typeof message.params === 'object' && !Array.isArray(message.params)) {
        params = message.params;
      }
      const meta = params?._meta !== null && typeof params?._meta === 'object' && !Array.isArray(params?._meta) ? params._meta : null;
      const bodyVersion = typeof meta?.['io.modelcontextprotocol/protocolVersion'] === 'string'
        ? meta['io.modelcontextprotocol/protocolVersion']
        : null;
      const headerVersionRaw = request.header('mcp-protocol-version');
      const headerVersion = headerVersionRaw !== null && headerVersionRaw.trim() !== '' ? headerVersionRaw.trim() : null;
      const sessionHeaderRaw = request.header('mcp-session-id');
      const sessionHeader = sessionHeaderRaw !== null && sessionHeaderRaw.trim() !== '' ? sessionHeaderRaw.trim() : null;

      const supported = this.server.supportedVersions();
      const legacyVersions = this.server.legacyVersions();

      // Era detection.
      let modern = false;
      if (sessionHeader === null) {
        if (method === 'server/discover') {
          modern = true;
        } else if (headerVersion !== null) {
          modern = !legacyVersions.includes(headerVersion);
        } else if (method !== 'initialize' && bodyVersion !== null) {
          modern = !legacyVersions.includes(bodyVersion);
        }
      }

      if (modern) {
        return await this.handleModern(request, message, token, traceId, id, hasId, headerVersion, bodyVersion, meta, supported);
      }
      return await this.handleLegacy(request, message, token, traceId, id, hasId, headerVersion, sessionHeader);
    } catch (err) {
      if (err instanceof McpException) {
        return this.errorResponse(err.httpStatus, err.jsonRpcCode, err.message, err.data, null, err.headers);
      }
      this.logger.error('mcp.internal_error', {
        exception: err?.name ?? 'Error',
        message: err?.message ?? String(err),
        trace_id: traceId,
      });
      return this.errorResponse(500, APP_INTERNAL_ERROR, 'Internal server error.');
    }
  }

  async handleModern(request, message, token, traceId, id, hasId, headerVersion, bodyVersion, meta, supported) {
    const method = String(message.method);

    // 1. Protocol version header and body agreement.
    if (headerVersion === null) {
      throw new McpException(400, HEADER_MISMATCH, 'Header mismatch: missing required MCP-Protocol-Version header.');
    }
    if (!supported.includes(headerVersion)) {
      throw new McpException(400, UNSUPPORTED_PROTOCOL_VERSION, 'Unsupported protocol version', {
        supported,
        requested: headerVersion,
      });
    }
    if (bodyVersion === null) {
      throw new McpException(400, HEADER_MISMATCH, 'Header mismatch: params._meta["io.modelcontextprotocol/protocolVersion"] is missing.');
    }
    if (bodyVersion !== headerVersion) {
      throw new McpException(400, HEADER_MISMATCH, `Header mismatch: MCP-Protocol-Version header "${headerVersion}" does not match body protocolVersion "${bodyVersion}".`);
    }

    // 2. Required per-request _meta fields (clientCapabilities).
    const capabilities = meta?.['io.modelcontextprotocol/clientCapabilities'];
    if (capabilities === undefined || capabilities === null || typeof capabilities !== 'object' || Array.isArray(capabilities)) {
      throw new McpException(400, INVALID_PARAMS, 'Invalid params: params._meta["io.modelcontextprotocol/clientCapabilities"] is required and must be an object.');
    }

    // 3. Mirrored standard headers must match the body.
    const headerMethod = request.header('mcp-method');
    if (headerMethod === null || headerMethod.trim() === '') {
      throw new McpException(400, HEADER_MISMATCH, 'Header mismatch: missing required Mcp-Method header.');
    }
    if (headerMethod.trim() !== method) {
      throw new McpException(400, HEADER_MISMATCH, `Header mismatch: Mcp-Method header "${headerMethod.trim()}" does not match body method "${method}".`);
    }
    if (method === 'tools/call' || LEGACY_NAME_METHODS.includes(method)) {
      const headerName = request.header('mcp-name');
      if (headerName === null || headerName.trim() === '') {
        throw new McpException(400, HEADER_MISMATCH, 'Header mismatch: missing required Mcp-Name header.');
      }
      const decodedName = decodeBase64Name(headerName.trim());
      if (decodedName === null) {
        throw new McpException(400, HEADER_MISMATCH, 'Header mismatch: Mcp-Name header is malformed or not valid UTF-8.');
      }
      if (method === 'tools/call') {
        const params = typeof message.params === 'object' && message.params !== null && !Array.isArray(message.params) ? message.params : {};
        const bodyName = params.name;
        if (typeof bodyName !== 'string' || bodyName === '') {
          throw new McpException(200, INVALID_PARAMS, 'Invalid params: tools/call requires a non-empty string "name".');
        }
        if (decodedName !== bodyName) {
          throw new McpException(400, HEADER_MISMATCH, `Header mismatch: Mcp-Name header "${decodedName}" does not match body value "${bodyName}".`);
        }
      }
    }

    // 4. Notifications (no id) are acknowledged without side effects.
    if (!hasId) {
      return jsonEmpty(202);
    }

    const context = {
      token_id: token.id,
      token_scopes: token.scopes,
      client: this.validator.clientSummary(request),
      client_info: extractClientInfo(meta),
      request_id: traceId,
      rpc_id: id,
      session_id: null,
      protocol_version: headerVersion,
      era: 'modern',
    };

    const response = await this.server.handleModern(message, token.scopes, context);
    this.logger.debug('mcp.request', {
      method,
      era: 'modern',
      token_id: token.id,
      trace_id: traceId,
    });
    return json(response, 200);
  }

  async handleLegacy(request, message, token, traceId, id, hasId, headerVersion, sessionHeader) {
    const method = String(message.method);
    const client = this.validator.clientSummary(request);

    if (method === 'initialize') {
      if (!hasId) {
        throw new McpException(400, INVALID_REQUEST, 'Invalid Request: initialize must be a request with an id.');
      }
      if (this.config.get('mcp.legacy_sessions') !== true) {
        throw new McpException(400, UNSUPPORTED_PROTOCOL_VERSION, 'Legacy initialize is disabled on this server; use protocol version 2026-07-28.', {
          supported: this.server.supportedVersions(),
        });
      }
      const params = typeof message.params === 'object' && message.params !== null && !Array.isArray(message.params) ? message.params : {};
      const initialized = this.server.initialize(params, token.id);
      const session = initialized.session;
      this.audit.record('session.created', {
        token_id: token.id,
        session_id: session.id,
        protocol_version: session.protocol_version,
        client,
      }, 'info');
      this.logger.debug('mcp.request', {
        method: 'initialize',
        era: 'legacy',
        protocol_version: session.protocol_version,
        token_id: token.id,
        trace_id: traceId,
      });
      const response = json({ jsonrpc: '2.0', id, result: initialized.result }, 200);
      return response.withHeader('Mcp-Session-Id', String(session.id));
    }

    if (this.config.get('mcp.legacy_sessions') !== true) {
      return this.errorResponse(400, APP_BAD_REQUEST, 'Legacy sessions are disabled on this server; use protocol version 2026-07-28.', null, id);
    }
    if (sessionHeader === null) {
      return this.errorResponse(400, APP_BAD_REQUEST, 'Bad Request: missing Mcp-Session-Id header. Send initialize first.', null, id);
    }
    const session = this.sessions.get(sessionHeader, token.id);
    if (session === null) {
      return this.errorResponse(404, APP_NOT_FOUND, 'Session not found, expired, or not owned by this token. Send initialize again.', null, id);
    }
    if (headerVersion !== null) {
      if (!this.server.supportedVersions().includes(headerVersion) || headerVersion !== session.protocol_version) {
        return this.errorResponse(400, UNSUPPORTED_PROTOCOL_VERSION, 'Unsupported or mismatched protocol version for this session.', {
          supported: [session.protocol_version],
          requested: headerVersion,
        }, id);
      }
    }

    if (!hasId) {
      return jsonEmpty(202);
    }

    const context = {
      token_id: token.id,
      token_scopes: token.scopes,
      client,
      client_info: typeof session.client_info === 'object' && session.client_info !== null ? session.client_info : {},
      request_id: traceId,
      rpc_id: id,
      session_id: session.id,
      protocol_version: session.protocol_version,
      era: 'legacy',
    };

    const response = await this.server.handleLegacy(message, session, token.scopes, context);
    this.logger.debug('mcp.request', {
      method,
      era: 'legacy',
      protocol_version: session.protocol_version,
      token_id: token.id,
      trace_id: traceId,
    });
    return json(response, 200);
  }

  async handleDelete(request, token) {
    if (this.config.get('mcp.legacy_sessions') !== true) {
      return this.errorResponse(405, APP_METHOD_NOT_ALLOWED, 'Method not allowed. Legacy session termination is disabled.', null, null, { Allow: 'POST' });
    }
    const sessionId = (request.header('mcp-session-id', '') ?? '').trim();
    if (sessionId === '') {
      return this.errorResponse(400, APP_BAD_REQUEST, 'Missing Mcp-Session-Id header.');
    }
    const session = this.sessions.get(sessionId, token.id);
    if (session === null) {
      return this.errorResponse(404, APP_NOT_FOUND, 'Session not found or expired.');
    }
    this.sessions.delete(sessionId);
    this.audit.record('session.terminated', {
      token_id: token.id,
      session_id: sessionId,
      client: this.validator.clientSummary(request),
    }, 'info');
    return jsonEmpty(204);
  }

  errorResponse(status, code, message, data = null, id = null, headers = {}) {
    const payload = jsonRpcError(id, code, message, data);
    return HttpResponse.json(payload, status, headers);
  }
}

function json(payload, status) {
  return HttpResponse.json(payload, status);
}

function jsonEmpty(status) {
  return HttpResponse.empty(status);
}

function extractClientInfo(meta) {
  const info = meta?.['io.modelcontextprotocol/clientInfo'];
  if (!info || typeof info !== 'object' || Array.isArray(info)) return { name: '', version: '' };
  return {
    name: String(info.name ?? '').slice(0, 100),
    version: String(info.version ?? '').slice(0, 50),
  };
}
