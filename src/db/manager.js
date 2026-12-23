/**
 * DatabaseManager: allowlisted connections, layered capability checks
 * (module switches -> token scope -> global permission -> connection grant ->
 * read-only overrides), query execution with result caps, and operation
 * revalidation before confirmation executes.
 */
import {
  DatabaseException, ValidationException, AuthorizationException, ToolException,
} from '../errors.js';
import { openConnection } from './drivers.js';
import { SchemaInspector, clipRows } from './schema.js';
import {
  classify, capabilityForKind, isDestructiveKind, SqlBuilder, quoteIdent, likeEscaped,
} from './sql.js';

const READ_STATEMENTS = ['SELECT', 'SHOW', 'DESCRIBE', 'EXPLAIN'];

export class DatabaseManager {
  constructor(config, authorization, audit, logger) {
    this.config = config;
    this.authorization = authorization;
    this.audit = audit;
    this.logger = logger;
    this.openConnections = new Map();
  }

  moduleEnabled() {
    return this.config.get('modules.database') === true
      && this.config.get('database.enabled') === true
      && this.config.get('permissions.database.enabled') === true;
  }

  assertModuleEnabled() {
    if (!this.moduleEnabled()) {
      throw new ToolException('The database module is disabled on this server.');
    }
  }

  resolveConnection(name) {
    this.assertModuleEnabled();
    const connections = this.config.get('database.connections', {});
    const connectionName = (name === undefined || name === null || name === '') ? this.config.get('database.default_connection', 'default') : String(name);
    const conn = connections[connectionName];
    if (!conn) {
      throw new ValidationException(`Unknown database connection: ${connectionName}`);
    }
    if (!conn.enabled) {
      throw new ValidationException(`Database connection is disabled: ${connectionName}`);
    }
    return { name: connectionName, config: conn };
  }

  /** Layered capability check. */
  requireCapability(tokenScopes, capability, connection, { mutating = false } = {}) {
    this.assertModuleEnabled();
    // Token scope
    if (!tokenScopes.includes(capability)) {
      throw new AuthorizationException(`Missing database capability: ${capability}`);
    }
    // Global permission
    const permissionKey = {
      db_read: 'read', db_write: 'write', db_delete: 'delete',
      db_schema: 'schema', db_export: 'export', db_drop: 'drop',
    }[capability];
    if (this.config.get(`permissions.database.${permissionKey}`) !== true) {
      throw new AuthorizationException(`Database capability disabled by permissions.database.${permissionKey}`);
    }
    if (this.config.get('permissions.database.readonly') === true && mutating) {
      throw new AuthorizationException('Database is in read-only mode (permissions.database.readonly).');
    }
    // Per-connection grant
    const grantKey = {
      db_read: 'read', db_write: 'write', db_delete: 'delete',
      db_schema: 'schema', db_export: 'export', db_drop: 'drop', connect: 'connect',
    }[capability] ?? 'read';
    if (connection.config.permissions?.[grantKey] !== true) {
      throw new AuthorizationException(`Database capability "${grantKey}" is not granted for connection ${connection.name}`);
    }
    // Read-only overrides (mutations only)
    if (mutating) {
      if (connection.config.readonly === true) {
        throw new AuthorizationException(`Connection ${connection.name} is read-only.`);
      }
    }
  }

  async getConnection(name) {
    const connection = this.resolveConnection(name);
    const cacheKey = connection.name;
    if (this.openConnections.has(cacheKey)) {
      return { connection, driver: this.openConnections.get(cacheKey) };
    }
    const driver = await openConnection(connection.config);
    this.openConnections.set(cacheKey, driver);
    this.audit.record('db.connection.opened', {
      connection: connection.name,
      driver: connection.config.driver,
    }, 'debug');
    return { connection, driver };
  }

  async closeAll() {
    for (const driver of this.openConnections.values()) {
      try { await driver.close(); } catch { /* ok */ }
    }
    this.openConnections.clear();
  }

  /** Run a SELECT-like query with row/byte caps. */
  async runCappedQuery(driver, sql, params, { capRows = true } = {}) {
    const maxRows = capRows ? this.config.get('database.max_result_rows') : null;
    const maxBytes = this.config.get('database.max_result_bytes');
    const result = await driver.query(sql, params, { maxRows });
    const clipped = clipRows(result.rows, maxBytes);
    return {
      rows: clipped.rows,
      columns: result.columns.length > 0 ? result.columns : (clipped.rows.length > 0 ? Object.keys(clipped.rows[0]) : []),
      affected: result.affected ?? 0,
      insertId: result.insertId ?? null,
      truncated: result.truncated || clipped.truncated,
      bytes: clipped.bytes,
    };
  }

  /**
   * db_execute_query: classify, check capability, run reads directly,
   * route write-class statements through confirmation when configured.
   */
  async executeQuery({ connectionName, sql, params, tokenScopes, tokenId, requireConfirmation, confirmation }) {
    const { connection, driver } = await this.getConnection(connectionName);
    const safeParams = Array.isArray(params) ? params.slice(0, 100) : [];
    for (const value of safeParams) {
      if (value !== null && typeof value === 'object') throw new ValidationException('params must be scalars.');
    }
    const classified = classify(sql);
    const kind = classified.kind;
    const started = Date.now();

    if (READ_STATEMENTS.includes(kind)) {
      // db_read callers may run read statements directly.
      if (!tokenScopes.includes('db_read')) {
        throw new AuthorizationException('Missing database capability: db_read');
      }
      if (connection.config.permissions?.read !== true) {
        throw new AuthorizationException(`Read capability is not granted for connection ${connection.name}`);
      }
      const result = await this.runCappedQuery(driver, sql, safeParams);
      this.audit.record('db.query', {
        kind,
        connection: connection.name,
        rows: result.rows.length,
        truncated: result.truncated,
        duration_ms: Date.now() - started,
      }, 'info');
      return {
        executed: true,
        kind,
        connection: connection.name,
        columns: result.columns,
        rows: result.rows,
        row_count: result.rows.length,
        affected: result.affected,
        insert_id: result.insertId,
        truncated: result.truncated,
        duration_ms: Date.now() - started,
      };
    }

    // Non-read statements require the matching capability.
    const requiredCapability = capabilityForKind(kind);
    if (requiredCapability === null || isDestructiveKind(kind)) {
      // Always confirmation-gated.
      const preview = {
        operation: kind,
        sql: sql.length > 500 ? sql.slice(0, 500) + '\u2026' : sql,
        connection: connection.name,
        affected_estimate: null,
        consequences: [`Statement of kind ${kind} is destructive and never executes without explicit confirmation.`],
      };
      return confirmation.prepare(tokenId, {
        type: 'execute_query',
        operation: kind,
        connection: connection.name,
        statements: [{ sql, params: safeParams }],
        preview,
      });
    }

    this.requireCapability(tokenScopes, requiredCapability, connection, { mutating: true });
    if (kind === 'UPDATE' && /where/i.test(sql) === false) {
      throw new ValidationException('Unfiltered UPDATE statements are refused.');
    }
    if (requireConfirmation && ['INSERT', 'UPDATE', 'REPLACE', 'CREATE', 'ALTER'].includes(kind)) {
      const preview = {
        operation: kind,
        sql: sql.length > 500 ? sql.slice(0, 500) + '\u2026' : sql,
        connection: connection.name,
        affected_estimate: null,
        consequences: [`Write-class statement (${kind}) requires confirmation (database.require_confirmation_for_destructive=true).`],
      };
      return confirmation.prepare(tokenId, {
        type: 'execute_query',
        operation: kind,
        connection: connection.name,
        statements: [{ sql, params: safeParams }],
        preview,
      });
    }
    const exec = await driver.execute(sql, safeParams);
    this.audit.record('db.mutation', {
      action: kind,
      connection: connection.name,
      affected: exec.affected,
      duration_ms: Date.now() - started,
    }, 'info');
    return {
      executed: true,
      kind,
      connection: connection.name,
      columns: [],
      rows: [],
      row_count: 0,
      affected: exec.affected,
      insert_id: exec.insertId,
      truncated: false,
      duration_ms: Date.now() - started,
    };
  }

  /** Re-validate a frozen operation before execution (all permission layers). */
  revalidateOperation(record, tokenScopes) {
    const operation = record.operation;
    const connection = this.resolveConnection(operation.connection);
    const kind = operation.operation;
    if (operation.type === 'execute_query') {
      if (READ_STATEMENTS.includes(kind)) {
        this.requireCapability(tokenScopes, 'db_read', connection);
        return;
      }
      const required = capabilityForKind(kind);
      this.requireCapability(tokenScopes, required ?? 'db_delete', connection, { mutating: true });
      return;
    }
    const capabilityByType = {
      delete_record: 'db_delete',
      truncate_table: 'db_delete',
      drop_table: 'db_drop',
      create_table_drop: 'db_schema',
      alter_table_drop: 'db_schema',
    };
    const capability = capabilityByType[operation.type];
    if (!capability) throw new DatabaseException('Unknown operation type in confirmation record.');
    this.requireCapability(tokenScopes, capability, connection, { mutating: true });
  }

  /** Execute the frozen statements of a confirmed operation. */
  async executeConfirmed(record) {
    const operation = record.operation;
    const { connection, driver } = await this.getConnection(operation.connection);
    const started = Date.now();
    let result;
    if (driver.driver === 'sqlite') {
      result = await driver.transaction(operation.statements);
    } else {
      let affected = 0;
      let insertId = null;
      for (const { sql, params } of operation.statements) {
        const exec = await driver.execute(sql, params ?? []);
        affected += exec.affected;
        if (exec.insertId) insertId = exec.insertId;
      }
      result = { affected, insertId };
    }
    this.audit.record('db.confirmation.executed', {
      token_id: record.token_id,
      operation_id: record.operation_id,
      operation: operation.operation ?? operation.type,
      connection: connection.name,
      affected: result.affected,
      duration_ms: Date.now() - started,
    }, 'info');
    return {
      operation_id: record.operation_id,
      executed: true,
      action: operation.operation ?? operation.type,
      connection: connection.name,
      table: operation.table ?? null,
      affected: result.affected,
      insert_id: result.insertId ?? null,
      duration_ms: Date.now() - started,
    };
  }
}
