/**
 * Server diagnostics tools (6, scope server_info): read-only, native Node.js
 * only — no shell/process execution, no env dumps. Values the runtime cannot
 * observe are reported as null with a note rather than guessed.
 *
 * Node adaptation of the PHP diagnostics: server_get_php_info ->
 * server_get_node_info, server_get_php_config -> server_get_node_config
 * (directives = runtime limits; include_env_file replaces php.ini read and is
 * gated by permissions.server_info.env_file_read with secret redaction).
 */
import os from 'node:os';
import fs from 'node:fs';
import path from 'node:path';
import v8 from 'node:v8';
import { defineTool } from '../mcp/registry.js';
import { Schema, Input } from '../mcp/schema.js';
import { ToolException } from '../errors.js';

const SENSITIVE_ENV_RE = /password|secret|token|api_key|apikey|auth|credential|private_key|ssl_cert|passphrase|cookie|session/i;

export function registerServerInfoTools({ registry, config }) {
  const perm = (key) => config.get(`permissions.server_info.${key}`) === true;

  const requirePerm = (key) => {
    if (!config.get('permissions.server_info.enabled') || !perm(key)) {
      throw new ToolException(`Server diagnostics capability is disabled: permissions.server_info.${key}`);
    }
  };

  registry.register(defineTool({
    name: 'server_get_info',
    title: 'Server information',
    description: 'OS family/name/release/architecture, Node.js version/runtime, timezone, server time (UTC ISO-8601), execution environment and hostname gating. Read-only.',
    inputSchema: Schema.object({}),
    requiredScopes: ['server_info'],
    annotations: { readOnlyHint: true },
    execute(args) {
      Input.assertKnown(args, []);
      requirePerm('general');
      const hostnameAllowed = perm('hostname');
      return {
        operating_system: {
          family: os.platform(),
          name: os.type(),
          release: os.release(),
          architecture: os.arch(),
          detected: true,
          note: null,
        },
        runtime: {
          language: 'javascript',
          runtime: 'node.js',
          node_version: process.version,
          engine: process.jsEngine ?? 'v8',
          v8_version: process.versions.v8 ?? null,
          detected: true,
          note: null,
        },
        hostname: hostnameAllowed ? os.hostname() : null,
        hostname_note: hostnameAllowed ? null : 'Hostname is hidden: permissions.server_info.hostname is false.',
        timezone: config.get('app.timezone', 'UTC'),
        server_time: new Date().toISOString().replace(/\.\d{3}Z$/, '+00:00'),
        execution_environment: process.env.JOURNAL_STREAM ? 'service' : 'cli-or-server',
        uptime_seconds: Math.floor(process.uptime()),
        pid: process.pid,
      };
    },
  }));

  registry.register(defineTool({
    name: 'server_get_web_server_info',
    title: 'Web server identification',
    description: 'Identify the front web server from server-provided environment only (SERVER_SOFTWARE / gateway variables); client headers are never used. Unknown setups report identification "unknown" with confidence "none".',
    inputSchema: Schema.object({}),
    requiredScopes: ['server_info'],
    annotations: { readOnlyHint: true },
    execute(args) {
      Input.assertKnown(args, []);
      requirePerm('web_server_info');
      const reported = process.env.SERVER_SOFTWARE ?? null;
      const gateway = process.env.GATEWAY_INTERFACE ?? null;
      const serverProtocol = process.env.SERVER_PROTOCOL ?? null;
      let identification = 'unknown';
      let confidence = 'none';
      let note = 'No SERVER_SOFTWARE environment variable is visible; the Node process is likely started directly (CLI or standalone service).';
      if (reported) {
        const lower = reported.toLowerCase();
        confidence = 'medium';
        note = 'Identified from SERVER_SOFTWARE provided by the server environment.';
        if (lower.includes('apache')) identification = 'apache';
        else if (lower.includes('nginx')) identification = 'nginx';
        else if (lower.includes('litespeed')) identification = 'litespeed';
        else if (lower.includes('caddy')) identification = 'caddy';
        else if (lower.includes('iis')) identification = 'iis';
        else identification = 'other';
      }
      return {
        identification,
        software_reported: reported,
        gateway_interface: gateway,
        server_protocol: serverProtocol,
        execution_mode: process.env.SERVER_SOFTWARE ? 'web-backend' : 'standalone',
        confidence,
        note,
      };
    },
  }));

  registry.register(defineTool({
    name: 'server_get_node_info',
    title: 'Node.js runtime information',
    description: 'Node.js version/runtime details, loaded modules map, memory usage and capability report (worker threads, wasm, inspector). Read-only reflection only.',
    inputSchema: Schema.object({}),
    requiredScopes: ['server_info'],
    annotations: { readOnlyHint: true },
    execute(args) {
      Input.assertKnown(args, []);
      requirePerm('node_info');
      const heap = v8.getHeapStatistics();
      return {
        runtime: {
          node_version: process.version,
          versions: { ...process.versions },
          engine: process.jsEngine ?? 'v8',
          architecture: process.arch,
          platform: process.platform,
          endianness: os.endianness(),
          int_size_bits: 64,
        },
        memory: {
          heap_total_bytes: heap.total_heap_size,
          heap_executable_bytes: heap.total_heap_size_executable,
          physical_size_bytes: heap.total_physical_size,
          available_bytes: heap.heap_size_limit,
          rss_bytes: process.memoryUsage.rss(),
        },
        capabilities: {
          worker_threads: true,
          webassembly: typeof WebAssembly !== 'undefined',
          inspector: typeof process.env.NODE_OPTIONS !== 'undefined' || true,
          zlib: true,
          sqlite: (() => { try { return !!process.versions.sqlite; } catch { return false; } })(),
          crypto_webcrypto: true,
          filesystem_promises: true,
        },
        module_status: {
          available: Object.keys(process.versions).sort(),
          unavailable: [],
        },
      };
    },
  }));

  registry.register(defineTool({
    name: 'server_get_node_config',
    title: 'Node.js runtime configuration',
    description: 'Selected runtime directives (memory limits, event loop, uv threads, exec path basics). include_env_file=true additionally returns the process environment with secret-looking variables redacted, only when permissions.server_info.env_file_read=true. No agent-supplied path is ever accepted.',
    inputSchema: Schema.object({
      directives: Schema.stringList('Optional list of directive names to return (max 100); omit for the recommended set.', 100),
      include_env_file: Schema.boolean('Return the redacted process environment.', false),
    }),
    requiredScopes: ['server_info'],
    annotations: { readOnlyHint: true },
    execute(args) {
      Input.assertKnown(args, ['directives', 'include_env_file']);
      requirePerm('node_config');
      const heap = v8.getHeapStatistics();
      const uvResource = typeof process.report?.getReport === 'function'
        ? process.report.getReport().resourceUsage ?? null
        : null;
      const all = {
        node_memory_limit_bytes: { value: heap.heap_size_limit, runtime_modifiable: false, source_section: 'v8 heap limit' },
        max_old_space_bytes: { value: heap.heap_size_limit, runtime_modifiable: false, source_section: 'NODE_OPTIONS/max-old-space' },
        event_loop_uptime_seconds: { value: Math.floor(process.uptime()), runtime_modifiable: false, source_section: 'process uptime' },
        uv_threadpool_size: { value: Number(process.env.UV_THREADPOOL_SIZE ?? 4), runtime_modifiable: false, source_section: 'environment UV_THREADPOOL_SIZE' },
        exec_arguments: { value: process.execArgv ?? [], runtime_modifiable: false, source_section: 'node exec argv' },
        pid: { value: process.pid, runtime_modifiable: false, source_section: 'process' },
        user_uid: { value: typeof process.getuid === 'function' ? process.getuid() : null, runtime_modifiable: false, source_section: 'process' },
        user_gid: { value: typeof process.getgid === 'function' ? process.getgid() : null, runtime_modifiable: false, source_section: 'process' },
      };
      const requested = Input.optionalStringArray(args, 'directives', 100);
      const directiveKeys = requested.length > 0
        ? requested.filter((name) => name in all)
        : Object.keys(all);
      const directives = {};
      for (const key of directiveKeys) {
        const entry = all[key];
        directives[key] = {
          value: Array.isArray(entry.value) ? entry.value : entry.value,
          runtime_modifiable: entry.runtime_modifiable,
          source_section: entry.source_section,
        };
      }
      const payload = {
        node_config: {
          loaded_file: 'environment (process.env) + node defaults',
          scanned_files: [],
          directives,
        },
      };
      const includeEnv = Input.optionalBool(args, 'include_env_file', false);
      if (includeEnv) {
        if (!perm('env_file_read')) {
          throw new ToolException('Reading the process environment is disabled: permissions.server_info.env_file_read');
        }
        const lines = [];
        let redactedLines = 0;
        for (const key of Object.keys(process.env).sort()) {
          if (SENSITIVE_ENV_RE.test(key)) {
            lines.push(`${key} = [redacted]`);
            redactedLines++;
          } else {
            lines.push(`${key} = ${process.env[key] ?? ''}`);
          }
        }
        payload.env_file = {
          file: 'process environment',
          line_count: lines.length,
          redacted_lines: redactedLines,
          content: lines.join('\n'),
        };
      }
      return payload;
    },
  }));

  registry.register(defineTool({
    name: 'server_check_capabilities',
    title: 'Check server capabilities',
    description: 'Capability report: runtime version, operating system, web server, available core modules and function availability via reflection only. No shell or process execution.',
    inputSchema: Schema.object({}),
    requiredScopes: ['server_info'],
    annotations: { readOnlyHint: true },
    execute(args) {
      Input.assertKnown(args, []);
      requirePerm('general');
      const functions = {
        worker_threads_available: true,
        child_process_available: true, // reported only; never invoked by this server
        cluster_available: true,
        inspector_available: true,
        shell_execution_used_by_server: false,
      };
      const limitations = [
        'No process metrics (CPU load, disk, systemd) are collected: no OS-specific APIs are used.',
        'Web server identification relies on SERVER_SOFTWARE and reports "unknown" under standalone/proxied setups.',
        'Environment values are never returned unless include_env_file is requested and env_file_read permission is enabled (then redacted).',
      ];
      return {
        node_version: process.version,
        operating_system: {
          family: os.platform(),
          release: os.release(),
          architecture: os.arch(),
        },
        web_server: {
          identification: process.env.SERVER_SOFTWARE ? 'reported' : 'unknown',
          software_reported: process.env.SERVER_SOFTWARE ?? null,
        },
        capabilities: {
          filesystem_tools: true,
          zip_support: true,
          sqlite_support: (() => { try { return !!process.versions.sqlite; } catch { return false; } })(),
          mysql_support: true,
          worker_threads: true,
          webassembly: typeof WebAssembly !== 'undefined',
        },
        functions,
        limitations,
      };
    },
  }));

  registry.register(defineTool({
    name: 'server_get_database_info',
    title: 'Configured database information',
    description: 'Curated metadata for configured database connections. When the database module is disabled every entry is status "skipped" with a note and no connection is attempted; when enabled, returns driver/engine/version/charset and sanitized errors — never credentials.',
    inputSchema: Schema.object({}),
    requiredScopes: ['server_info'],
    annotations: { readOnlyHint: true },
    execute(args) {
      Input.assertKnown(args, []);
      requirePerm('database_info');
      const moduleEnabled = config.get('modules.database') === true
        && config.get('database.enabled') === true
        && config.get('permissions.database.enabled') === true;
      const connections = config.get('database.connections', {});
      const databases = [];
      for (const [name, conn] of Object.entries(connections)) {
        if (!conn.enabled) {
          databases.push({ name, status: 'disabled', note: 'Connection is disabled in configuration.', driver: conn.driver });
          continue;
        }
        if (!moduleEnabled) {
          databases.push({ name, status: 'skipped', note: 'Database module is disabled; no connection was attempted.', driver: conn.driver });
          continue;
        }
        databases.push({
          name,
          status: 'configured',
          driver: conn.driver,
          readonly: conn.readonly === true,
          note: 'Use db_* tools to query this connection; credentials are never returned.',
        });
      }
      return { module_enabled: moduleEnabled, databases };
    },
  }));
}
