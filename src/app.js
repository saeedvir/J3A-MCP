/**
 * Application bootstrap and HTTP front controller: routes /mcp, /health,
 * /config-mcp, / and 404s. Wires the container (config, logger, security,
 * filesystem services, ZIP manager, tool registry, MCP server/transport).
 */
import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
import { loadConfig, MODERN_VERSION } from './config.js';
import { ConfigError } from './errors.js';
import { Logger, AuditLogger } from './logger.js';
import {
  Authentication, Authorization, RateLimiter, SessionStore, SecurityValidator,
} from './security.js';
import { PathGuard } from './pathguard.js';
import { FileReader, FileWriter, DirectoryScanner, DirectoryManager, FileManager, FileSearcher } from './fsservice.js';
import { ZipManager } from './zip.js';
import { ToolRegistry, ToolDispatcher } from './mcp/registry.js';
import { McpServer } from './mcp/server.js';
import { StreamableHttpTransport } from './mcp/transport.js';
import { registerFilesystemTools } from './tools/filesystem.js';
import { registerServerInfoTools } from './tools/serverinfo.js';
import { registerDatabaseTools } from './tools/database.js';
import { DatabaseManager } from './db/manager.js';
import { ConfirmationManager } from './db/confirmation.js';
import { DatabaseExporter } from './db/exporter.js';
import { ConfigUiController } from './configui.js';
import { HttpResponse, HttpRequest } from './core/http.js';
import {
  APP_NOT_FOUND, APP_METHOD_NOT_ALLOWED, APP_INTERNAL_ERROR, APP_UNAUTHORIZED,
  error as jsonRpcError, encode,
} from './mcp/jsonrpc.js';

const DEFAULT_INSTRUCTIONS = 'File-management MCP server for a single isolated workspace. All paths are relative to the workspace root. Prefer read/search before writing, use expected_sha256 for safe edits, and never attempt to escape the workspace.';

export class Application {
  constructor(services) {
    this.s = services; // { config, logger, audit, validator, authentication, authorization, rateLimiter, sessions, guard, reader, writer, scanner, dirs, files, searcher, zip, registry, dispatcher, server, transport, dbManager, confirmation, exporter, configUi }
  }

  async handle(request) {
    const { config, logger } = this.s;
    try {
      const normalized = (() => {
        const trimmed = request.path.replace(/\/+$/, '');
        return trimmed === '' ? '/' : trimmed;
      })();
      const mcpEndpoint = String(config.get('mcp.endpoint', '/mcp')).replace(/\/+$/, '') || '/';
      const healthEndpoint = String(config.get('diagnostics.health_endpoint', '/health')).replace(/\/+$/, '') || '/';
      const basePath = String(config.get('mcp.base_path', '/')).replace(/\/+$/, '') || '/';
      let path = normalized;
      if (basePath !== '/') {
        if (path === basePath) path = '/';
        else if (path.startsWith(basePath + '/')) path = path.slice(basePath.length);
        else return this.jsonError(404, APP_NOT_FOUND, 'Not found.');
      }

      if (path === mcpEndpoint) return await this.s.transport.handle(request);
      if (path === healthEndpoint) return this.handleHealth(request);
      if (path === '/config-mcp' || path === '/config-mcp/') return this.s.configUi.handle(request);
      if (path === '/') return this.handleRoot(request);
      return this.jsonError(404, APP_NOT_FOUND, 'Not found.');
    } catch (err) {
      logger.error('http.unhandled_exception', {
        exception: err?.name ?? 'Error',
        message: err?.message ?? String(err),
      });
      return this.jsonError(500, APP_INTERNAL_ERROR, 'Internal server error.');
    }
  }

  jsonError(status, code, message, headers = {}) {
    return HttpResponse.json({ error: { code, message } }, status, headers);
  }

  handleHealth(request) {
    const { config } = this.s;
    if (request.method !== 'GET') {
      return this.jsonError(405, APP_METHOD_NOT_ALLOWED, 'Method not allowed. Use GET.', { Allow: 'GET' });
    }
    if (config.get('diagnostics.public_health') !== true) {
      try {
        this.s.authentication.authenticate(request.header('authorization'));
      } catch (err) {
        return HttpResponse.json({ error: { code: APP_UNAUTHORIZED, message: err.message } }, 401, {
          'WWW-Authenticate': 'Bearer realm="mcp", error="invalid_token"',
        });
      }
    }
    const root = config.get('workspace.rootResolved');
    let workspaceReadable = false;
    try { workspaceReadable = fs.statSync(root).isDirectory(); } catch { /* false */ }
    const payload = {
      status: 'ok',
      name: config.get('app.name'),
      version: config.get('app.version'),
      time: new Date().toISOString().replace(/\.\d{3}Z$/, '+00:00'),
      mcp_endpoint: config.get('mcp.endpoint'),
      protocol_versions: config.get('mcp.supported_versions'),
      legacy_sessions: config.get('mcp.legacy_sessions'),
      workspace_readable: workspaceReadable,
      services: {
        zip: true,
        zlib: true,
        sqlite: !!process.versions.sqlite,
      },
    };
    return HttpResponse.json(payload, 200, { 'Cache-Control': 'no-store' });
  }

  handleRoot(request) {
    const { config } = this.s;
    if (request.method !== 'GET') {
      return this.jsonError(405, APP_METHOD_NOT_ALLOWED, 'Method not allowed. Use GET.', { Allow: 'GET' });
    }
    return HttpResponse.json({
      name: config.get('app.name'),
      version: config.get('app.version'),
      transport: 'mcp-streamable-http',
      mcp_endpoint: config.get('mcp.endpoint'),
      health_endpoint: config.get('diagnostics.health_endpoint'),
    }, 200, { 'Cache-Control': 'no-store' });
  }
}

/** Build the full service container from a loaded config. */
export function bootstrap(config) {
  const logger = new Logger(config);
  const audit = new AuditLogger(logger);
  const validator = new SecurityValidator(config);
  const authentication = new Authentication(config);
  const authorization = new Authorization(config);
  const rateLimiter = new RateLimiter(config);
  const sessions = new SessionStore(config);
  const guard = new PathGuard(config);
  const scanner = new DirectoryScanner(config, guard);
  const reader = new FileReader(config, guard);
  const writer = new FileWriter(config, guard);
  const dirs = new DirectoryManager(config, guard, scanner);
  const files = new FileManager(config, guard, scanner);
  const searcher = new FileSearcher(config, guard, scanner);
  const zip = new ZipManager(config, guard, scanner);
  const registry = new ToolRegistry();
  const dispatcher = new ToolDispatcher(registry, authorization, audit, logger);
  const server = new McpServer(config, dispatcher, sessions);
  const transport = new StreamableHttpTransport(config, validator, authentication, rateLimiter, server, sessions, audit, logger);
  const confirmation = new ConfirmationManager(config, audit);
  const exporter = new DatabaseExporter(config);
  const dbManager = new DatabaseManager(config, authorization, audit, logger);

  // Ensure database.export_directory exists on demand (created lazily by exporter too).
  try { fs.mkdirSync(exporter.exportDirectory, { recursive: true }); } catch { /* validated earlier if enabled */ }

  registerFilesystemTools({ registry, config, guard, reader, writer, scanner, dirs, files, searcher, zip, dispatcher });
  if (config.get('modules.server_info') !== false) {
    registerServerInfoTools({ registry, config });
  }
  if (config.get('modules.database') === true && config.get('database.enabled') === true
    && config.get('permissions.database.enabled') === true) {
    registerDatabaseTools({ registry, config, dbManager, confirmation, exporter });
  }

  return {
    config, logger, audit, validator, authentication, authorization, rateLimiter,
    sessions, guard, reader, writer, scanner, dirs, files, searcher, zip,
    registry, dispatcher, server, transport, dbManager, confirmation, exporter,
  };
}

/**
 * Create the HTTP server. Config path resolution: --config -> env -> <root>/.assistant-config.
 * Returns { server, application, reload(), close() }.
 */
export function createServer({ configPath = null, projectRoot = null, basePath = '/' } = {}) {
  let config = loadConfig(configPath, projectRoot);
  config.data.mcp.base_path = basePath;

  let application = null;
  const build = () => {
    const services = bootstrap(config);
    services.configUi = new ConfigUiController(
      config, services.audit, services.logger, services.rateLimiter, services.validator,
      () => {
        // Rebuild the container in place after a validated config save.
        try {
          const fresh = loadConfig(config.configPath, projectRoot);
          fresh.data.mcp.base_path = basePath;
          config = fresh;
          const nextServices = bootstrap(fresh);
          nextServices.configUi = new ConfigUiController(
            fresh, nextServices.audit, nextServices.logger, nextServices.rateLimiter, nextServices.validator,
            buildCallback,
          );
          application = new Application(nextServices);
          return true;
        } catch {
          // Reload failed (e.g. env var removed): keep serving with the previous config.
          return false;
        }
      },
    );
    application = new Application(services);
  };
  const buildCallback = () => application?.s?.configUi?.onConfigChanged?.();

  build();

  const server = http.createServer((req, res) => {
    const chunks = [];
    let size = 0;
    let aborted = false;
    req.on('data', (chunk) => {
      if (aborted) return;
      size += chunk.length;
      const declaredMax = parseInt(String(req.headers['content-length'] ?? '0'), 10);
      const limit = Math.max(size, Number.isFinite(declaredMax) ? declaredMax : 0);
      if (limit > 33554432 + 65536) { // absolute hard cap (max config limit + slack)
        aborted = true;
        res.writeHead(413, { 'Content-Type': 'application/json; charset=utf-8' });
        res.end(encode(jsonRpcError(null, 1004, 'Request body exceeds the maximum allowed size.')));
        req.destroy();
        return;
      }
      chunks.push(chunk);
    });
    req.on('error', () => { try { res.destroy(); } catch { /* ok */ } });
    req.on('end', async () => {
      if (aborted) return;
      const headers = {};
      for (const [name, value] of Object.entries(req.headers)) {
        headers[name.toLowerCase()] = Array.isArray(value) ? value.join(', ') : String(value);
      }
      const request = new HttpRequest({
        method: req.method ?? 'GET',
        path: req.url ?? '/',
        headers,
        body: Buffer.concat(chunks).toString('utf8'),
        ip: req.socket?.remoteAddress ?? null,
        secure: req.socket?.encrypted === true,
      });
      try {
        const response = await Promise.resolve(application.handle(request));
        response.send(res);
      } catch {
        if (!res.headersSent) {
          try {
            HttpResponse.json({ error: { code: APP_INTERNAL_ERROR, message: 'Internal server error.' } }, 500).send(res);
          } catch {
            try { res.destroy(); } catch { /* ok */ }
          }
        } else {
          try { res.destroy(); } catch { /* ok */ }
        }
      }
    });
  });

  return {
    server,
    get application() { return application; },
    get config() { return config; },
    async close() {
      try {
        const dbManager = application?.s?.dbManager;
        if (dbManager) await dbManager.closeAll();
      } catch { /* ok */ }
      return new Promise((resolve) => server.close(() => resolve()));
    },
  };
}

export { MODERN_VERSION };
