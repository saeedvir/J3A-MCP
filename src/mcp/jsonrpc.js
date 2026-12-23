/** JSON-RPC 2.0 / MCP message helpers and error code constants. */

export const PARSE_ERROR = -32700;
export const INVALID_REQUEST = -32600;
export const METHOD_NOT_FOUND = -32601;
export const INVALID_PARAMS = -32602;
export const INTERNAL_ERROR = -32603;

// MCP-reserved errors used by this server (2026-07-28 and earlier revisions).
export const HEADER_MISMATCH = -32020;
export const UNSUPPORTED_PROTOCOL_VERSION = -32022;

// Application errors (positive 1000-series).
export const APP_UNAUTHORIZED = 1001;
export const APP_FORBIDDEN = 1002;
export const APP_RATE_LIMITED = 1003;
export const APP_PAYLOAD_TOO_LARGE = 1004;
export const APP_UNSUPPORTED_MEDIA_TYPE = 1005;
export const APP_BAD_REQUEST = 1006;
export const APP_NOT_FOUND = 1007;
export const APP_METHOD_NOT_ALLOWED = 1008;
export const APP_INTERNAL_ERROR = 1009;

export function success(id, result) {
  return { jsonrpc: '2.0', id, result };
}

export function error(id, code, message, data = null) {
  const err = { code, message };
  if (data !== null && data !== undefined) err.data = data;
  const response = { jsonrpc: '2.0' };
  if (id !== null && id !== undefined) response.id = id;
  response.error = err;
  return response;
}

export function encode(payload) {
  try {
    return JSON.stringify(payload);
  } catch {
    return '{"jsonrpc":"2.0","error":{"code":-32603,"message":"Internal error"}}';
  }
}

export function validId(id) {
  return Number.isInteger(id) || (typeof id === 'string' && id !== '' && Buffer.byteLength(id, 'utf8') <= 200);
}

export function safeId(value) {
  return validId(value) ? value : null;
}

/** McpException carries HTTP status, JSON-RPC code, optional data and headers. */
export class McpException extends Error {
  constructor(httpStatus, jsonRpcCode, message, data = null, headers = null) {
    super(message);
    this.httpStatus = httpStatus;
    this.jsonRpcCode = jsonRpcCode;
    this.data = data;
    this.headers = headers;
    this.name = 'McpException';
  }
}
