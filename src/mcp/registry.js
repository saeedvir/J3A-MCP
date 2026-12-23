/** Tool registry and dispatcher: registration, deterministic ordering,
 * scope-based visibility, execution and audit hooks. */
import { ToolNotFoundException, AssistantError } from '../errors.js';
import { INVALID_PARAMS } from './jsonrpc.js';

export class ToolRegistry {
  constructor() {
    this.tools = new Map();
  }

  register(tool) {
    if (this.tools.has(tool.name)) {
      throw new Error(`Tool "${tool.name}" is already registered.`);
    }
    this.tools.set(tool.name, tool);
  }

  get(name) {
    return this.tools.get(name) ?? null;
  }

  /** All tools, deterministically sorted by name. */
  all() {
    return [...this.tools.values()].sort((a, b) => a.name.localeCompare(b.name));
  }

  visibleFor(effectiveScopes) {
    return this.all().filter((tool) => tool.requiredScopes().every((scope) => effectiveScopes.includes(scope)));
  }
}

export class ToolDispatcher {
  constructor(registry, authorization, audit, logger) {
    this.registry = registry;
    this.authorization = authorization;
    this.audit = audit;
    this.logger = logger;
  }

  /** Tool definitions visible to the given effective scopes. */
  definitionsFor(tokenScopes) {
    const effective = this.authorization.effectiveScopes(tokenScopes);
    return this.registry.visibleFor(effective).map((tool) => tool.definition());
  }

  /** Execute a tool; returns the MCP result envelope pieces (async-safe). */
  async call(name, args, tokenScopes, context) {
    const effective = this.authorization.effectiveScopes(tokenScopes);
    const tool = this.registry.get(name);
    if (!tool || !tool.requiredScopes().every((scope) => effective.includes(scope))) {
      // Indistinguishable from an unknown tool: no disclosure of existence.
      throw new ToolNotFoundException(`Unknown tool: ${name}`);
    }
    const started = Date.now();
    const safeArgs = args && typeof args === 'object' && !Array.isArray(args) ? args : {};
    let ok = false;
    let errorText = null;
    let result;
    try {
      result = await tool.execute(safeArgs, context);
      ok = true;
    } catch (err) {
      if (err instanceof AssistantError) {
        ok = false;
        errorText = err.message;
      } else {
        this.logger.error('tool.internal_error', {
          tool: name,
          exception: err?.name ?? 'Error',
          message: err?.message ?? String(err),
          trace_id: context?.request_id ?? null,
        });
        errorText = 'Internal tool error.';
      }
      result = null;
    }
    const durationMs = Date.now() - started;
    this.audit.record('tool.call', {
      tool: name,
      arguments: this.audit.summarizeArguments(safeArgs),
      ok,
      duration_ms: durationMs,
      token_id: context?.token_id ?? null,
      client: context?.client ?? null,
      request_id: context?.request_id ?? null,
      session_id: context?.session_id ?? null,
      ...(errorText !== null ? { error: errorText.slice(0, 300) } : {}),
    }, ok ? 'info' : 'warning');

    if (!ok) {
      return { content: [{ type: 'text', text: errorText }], isError: true };
    }
    return {
      content: [{ type: 'text', text: JSON.stringify(result ?? {}, null, 2) }],
      structuredContent: result ?? {},
      isError: false,
    };
  }

  /** Record file.mutation audit events for non-read-only tools. */
  recordMutation(toolName, targetPath, context) {
    this.audit.record('file.mutation', {
      tool: toolName,
      path: targetPath,
      token_id: context?.token_id ?? null,
      client: context?.client ?? null,
      request_id: context?.request_id ?? null,
    }, 'info');
  }
}

/** Simple closure-backed tool implementation (mirrors ClosureTool). */
export function defineTool({ name, title, description, inputSchema, requiredScopes, annotations, execute }) {
  const scopeList = [...(requiredScopes ?? [])];
  return {
    name,
    title,
    description,
    inputSchema,
    annotations,
    execute,
    requiredScopes() { return scopeList; },
    definition() {
      return {
        name: this.name,
        title: this.title,
        description: this.description,
        inputSchema: this.inputSchema,
        annotations: this.annotations,
      };
    },
  };
}
