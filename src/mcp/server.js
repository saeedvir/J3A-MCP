/**
 * Protocol logic for the dual-era MCP server:
 *  - Modern (2026-07-28): stateless requests with per-request _meta,
 *    resultType on every result.
 *  - Legacy (2025-11-25 / 2025-06-18 / 2025-03-26): initialize handshake +
 *    session-scoped calls.
 */
import { Config } from '../config.js';
import { success } from './jsonrpc.js';
import { McpException, INVALID_PARAMS, UNSUPPORTED_PROTOCOL_VERSION, METHOD_NOT_FOUND } from './jsonrpc.js';
import { ToolNotFoundException } from '../errors.js';

export const MODERN_VERSION = '2026-07-28';

export class McpServer {
  constructor(config, dispatcher, sessions) {
    this.config = config;
    this.dispatcher = dispatcher;
    this.sessions = sessions;
  }

  supportedVersions() {
    return [...this.config.get('mcp.supported_versions', [MODERN_VERSION])];
  }

  legacyVersions() {
    return this.supportedVersions().filter((v) => v !== MODERN_VERSION);
  }

  serverInfo() {
    return this.config.serverInfo();
  }

  discoverResult() {
    return {
      resultType: 'complete',
      supportedVersions: this.supportedVersions(),
      capabilities: { tools: {} },
      _meta: { 'io.modelcontextprotocol/serverInfo': this.serverInfo() },
      instructions: this.config.get('mcp.instructions', ''),
      ttlMs: 600000,
      cacheScope: 'public',
    };
  }

  /** Legacy initialize handshake: negotiate version + create session. */
  initialize(params, tokenId) {
    const legacy = this.legacyVersions();
    if (legacy.length === 0) {
      throw new McpException(400, UNSUPPORTED_PROTOCOL_VERSION, 'Legacy initialize is not supported by this server.', {
        supported: this.supportedVersions(),
      });
    }
    const requested = params?.protocolVersion;
    const negotiated = typeof requested === 'string' && legacy.includes(requested) ? requested : legacy[0];
    let clientInfo = {};
    if (params?.clientInfo && typeof params.clientInfo === 'object') {
      clientInfo = {
        name: String(params.clientInfo.name ?? '').slice(0, 100),
        version: String(params.clientInfo.version ?? '').slice(0, 50),
      };
    }
    const session = this.sessions.create(tokenId, negotiated, clientInfo);
    return {
      result: {
        protocolVersion: negotiated,
        capabilities: { tools: {} },
        serverInfo: this.serverInfo(),
        instructions: this.config.get('mcp.instructions', ''),
      },
      session,
    };
  }

  /** Dispatch a modern (2026-07-28) JSON-RPC request. */
  async handleModern(message, tokenScopes, context) {
    const id = message.id;
    const method = String(message.method);
    const params = this.params(message);
    let result;
    switch (method) {
      case 'server/discover':
        result = this.discoverResult();
        break;
      case 'ping':
        result = this.modernResult({});
        break;
      case 'tools/list':
        result = this.modernResult({
          tools: this.listTools(params, tokenScopes),
          ttlMs: 60000,
          cacheScope: 'private',
        });
        break;
      case 'tools/call':
        result = this.modernResult(await this.callTool(params, tokenScopes, context));
        break;
      default:
        throw new McpException(404, METHOD_NOT_FOUND, `Method not found: ${method}`);
    }
    return success(id, result);
  }

  /** Dispatch a legacy session-scoped JSON-RPC request. */
  async handleLegacy(message, session, tokenScopes, context) {
    const id = message.id;
    const method = String(message.method);
    const params = this.params(message);
    let result;
    switch (method) {
      case 'ping':
        result = {};
        break;
      case 'tools/list':
        result = { tools: this.listTools(params, tokenScopes) };
        break;
      case 'tools/call':
        result = await this.callTool(params, tokenScopes, context);
        break;
      default:
        throw new McpException(200, METHOD_NOT_FOUND, `Method not found: ${method}`);
    }
    return success(id, result);
  }

  modernResult(result) {
    let meta = { 'io.modelcontextprotocol/serverInfo': this.serverInfo() };
    if (result && typeof result._meta === 'object' && result._meta !== null) {
      meta = { ...result._meta, ...meta };
    }
    return { resultType: 'complete', ...result, _meta: meta };
  }

  listTools(params, tokenScopes) {
    if (params && 'cursor' in params && params.cursor !== null && params.cursor !== '') {
      throw new McpException(200, INVALID_PARAMS, 'Invalid cursor: this server returns all available tools in a single page.');
    }
    return this.dispatcher.definitionsFor(tokenScopes);
  }

  async callTool(params, tokenScopes, context) {
    if (!params || typeof params.name !== 'string' || params.name.trim() === '') {
      throw new McpException(200, INVALID_PARAMS, 'Invalid params: tools/call requires a non-empty string "name".');
    }
    let args = {};
    if ('arguments' in params && params.arguments !== null && params.arguments !== undefined) {
      if (typeof params.arguments !== 'object' || Array.isArray(params.arguments)) {
        throw new McpException(200, INVALID_PARAMS, 'Invalid params: "arguments" must be an object.');
      }
      args = params.arguments;
    }
    try {
      return await this.dispatcher.call(params.name, args, tokenScopes, context);
    } catch (err) {
      if (err instanceof ToolNotFoundException) {
        throw new McpException(200, INVALID_PARAMS, err.message);
      }
      throw err;
    }
  }

  params(message) {
    if (!('params' in message) || message.params === null || message.params === undefined) return {};
    const params = message.params;
    if (typeof params !== 'object' || Array.isArray(params)) {
      throw new McpException(200, INVALID_PARAMS, 'Invalid params: "params" must be an object.');
    }
    return params;
  }
}
