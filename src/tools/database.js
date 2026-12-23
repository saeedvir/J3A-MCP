/**
 * Database tools (30): discovery/schema inspection (13, db_read), query/record
 * reads (5, db_read), mutations (7, db_write/db_delete/db_schema/db_drop),
 * confirmation lifecycle (2, db_read) and exports (3, db_export). Registered
 * only when modules.database=true, database.enabled=true and
 * permissions.database.enabled=true.
 */
import fs from 'node:fs';
import path from 'node:path';
import { defineTool } from '../mcp/registry.js';
import { Schema, Input } from '../mcp/schema.js';
import { ToolException, ValidationException, NotFoundException } from '../errors.js';
import { SqlBuilder, quoteIdent, likeEscaped, renderColumnDefinition, validateColumnDefinition, classify } from '../db/sql.js';
import { SchemaInspector } from '../db/schema.js';

function connectionArgs(args) {
  return {
    connection: Input.nullableString(args, 'connection', 64),
    database: Input.nullableString(args, 'database', 255),
  };
}

function parsePagination(args, config) {
  const maxLimit = config.get('limits.pagination.max_limit');
  const page = Input.nullableInt(args, 'page', 1, 100000);
  let limit = Input.nullableInt(args, 'limit', 1, maxLimit);
  let offset = Input.nullableInt(args, 'offset', 0, null);
  return { page: page ?? 1, limit: limit ?? config.get('database.max_result_rows', 500), offset: offset ?? 0 };
}

export function registerDatabaseTools({ registry, config, dbManager, confirmation, exporter }) {
  const rowsMax = () => config.get('database.max_result_rows', 500);

  const requireTable = (args) => {
    const table = Input.requiredString(args, 'table', 255, 1);
    if (!/^[A-Za-z_][A-Za-z0-9_$]*$/.test(table)) {
      throw new ValidationException(`Invalid table name: ${table.slice(0, 64)}`);
    }
    return table;
  };

  const register = (tool) => registry.register(tool);

  /* ---------------------- Discovery / schema (13, db_read) ------------------ */

  register(defineTool({
    name: 'db_list_connections',
    title: 'List database connections',
    description: 'List configured database connections (allowlist only): name, enabled, readonly, default. No hosts or credentials are returned.',
    inputSchema: Schema.object({}),
    requiredScopes: ['db_read'],
    annotations: { readOnlyHint: true },
    execute(args, context) {
      Input.assertKnown(args, []);
      dbManager.assertModuleEnabled();
      const connections = config.get('database.connections', {});
      const defaultConnection = config.get('database.default_connection', 'default');
      return {
        default_connection: defaultConnection,
        connections: Object.entries(connections).map(([name, conn]) => ({
          name,
          enabled: conn.enabled === true,
          readonly: conn.readonly === true,
          default: name === defaultConnection,
        })),
        note: 'Only configured connection names are usable; agents cannot supply hosts or credentials.',
      };
    },
  }));

  register(defineTool({
    name: 'db_test_connection',
    title: 'Test a database connection',
    description: 'Open a configured connection and return engine/version/charset and duration. Failures are sanitized.',
    inputSchema: Schema.object({
      connection: Schema.nullableString('Configured connection name; omit for the default.', 64),
      database: Schema.nullableString('Optional schema/database selector (MySQL).', 255),
    }),
    requiredScopes: ['db_read'],
    annotations: { readOnlyHint: true },
    execute(args) {
      Input.assertKnown(args, ['connection', 'database']);
      dbManager.assertModuleEnabled();
      const started = Date.now();
      return (async () => {
        const { connection, driver } = await dbManager.getConnection(args.connection);
        const info = await driver.serverInfo(args.database);
        return {
          connection: connection.name,
          driver: connection.config.driver,
          pdo_driver: connection.config.driver,
          status: 'ok',
          engine: info.engine,
          version: info.version,
          detected: true,
          note: null,
          duration_ms: Date.now() - started,
        };
      })();
    },
  }));

  register(defineTool({
    name: 'db_get_server_info',
    title: 'Database server information',
    description: 'Engine, server version, active database, charset, collation and server timezone for a configured connection.',
    inputSchema: Schema.object({
      connection: Schema.nullableString('Connection name.', 64),
      database: Schema.nullableString('Optional schema selector (MySQL).', 255),
    }),
    requiredScopes: ['db_read'],
    annotations: { readOnlyHint: true },
    execute(args) {
      Input.assertKnown(args, ['connection', 'database']);
      dbManager.assertModuleEnabled();
      return (async () => {
        const { connection, driver } = await dbManager.getConnection(args.connection);
        const info = await driver.serverInfo(args.database);
        return { connection: connection.name, ...info };
      })();
    },
  }));

  register(defineTool({
    name: 'db_list_databases',
    title: 'List databases',
    description: 'List visible databases/schemas (system schemas hidden) for a configured connection.',
    inputSchema: Schema.object({
      connection: Schema.nullableString('Connection name.', 64),
      database: Schema.nullableString('Optional schema selector (MySQL).', 255),
    }),
    requiredScopes: ['db_read'],
    annotations: { readOnlyHint: true },
    execute(args) {
      Input.assertKnown(args, ['connection', 'database']);
      dbManager.assertModuleEnabled();
      return (async () => {
        const { connection, driver } = await dbManager.getConnection(args.connection);
        dbManager.requireCapability(contextScopes(context), 'db_read', connection);
        const inspector = new SchemaInspector(driver);
        const { databases } = await inspector.listDatabases(args.database);
        return { connection: connection.name, databases };
      })();
    },
  }));

  const contextScopes = (context) => context?.token_scopes ?? [];

  register(defineTool({
    name: 'db_list_tables',
    title: 'List tables',
    description: 'Paginated list of tables in a schema/database of a configured connection.',
    inputSchema: Schema.object({
      connection: Schema.nullableString('Connection name.', 64),
      database: Schema.nullableString('Optional schema selector (MySQL).', 255),
      page: Schema.integer('1-based page number.', 1, 100000, { default: 1 }),
      limit: Schema.integer('Items per page.', 1, null),
    }),
    requiredScopes: ['db_read'],
    annotations: { readOnlyHint: true },
    execute(args, context) {
      Input.assertKnown(args, ['connection', 'database', 'page', 'limit']);
      dbManager.assertModuleEnabled();
      return (async () => {
        const { connection, driver } = await dbManager.getConnection(args.connection);
        dbManager.requireCapability(contextScopes(context), 'db_read', connection);
        const inspector = new SchemaInspector(driver);
        const rows = await inspector.listTables(args.database);
        const { page, limit } = parsePagination(args, config);
        const total = rows.length;
        const pages = Math.max(1, Math.ceil(total / limit));
        const safePage = Math.min(page, pages);
        const items = rows.slice((safePage - 1) * limit, safePage * limit).map((row) => ({
          name: row.name ?? row.TABLE_NAME ?? row.table_name,
          type: row.type ?? 'table',
        }));
        return { connection: connection.name, items, total, page: safePage, limit, has_more: safePage * limit < total };
      })();
    },
  }));

  register(defineTool({
    name: 'db_list_views',
    title: 'List views',
    description: 'List views in a schema/database of a configured connection.',
    inputSchema: Schema.object({
      connection: Schema.nullableString('Connection name.', 64),
      database: Schema.nullableString('Optional schema selector (MySQL).', 255),
    }),
    requiredScopes: ['db_read'],
    annotations: { readOnlyHint: true },
    execute(args, context) {
      Input.assertKnown(args, ['connection', 'database']);
      dbManager.assertModuleEnabled();
      return (async () => {
        const { connection, driver } = await dbManager.getConnection(args.connection);
        dbManager.requireCapability(contextScopes(context), 'db_read', connection);
        const inspector = new SchemaInspector(driver);
        const views = await inspector.listViews(args.database);
        return { connection: connection.name, views };
      })();
    },
  }));

  const tableInspectionTool = (name, title, description, run) => register(defineTool({
    name,
    title,
    description,
    inputSchema: Schema.object({
      connection: Schema.nullableString('Connection name.', 64),
      database: Schema.nullableString('Optional schema selector (MySQL).', 255),
      table: Schema.string('Table name.', 1, 255),
    }, ['table']),
    requiredScopes: ['db_read'],
    annotations: { readOnlyHint: true },
    execute(args, context) {
      Input.assertKnown(args, ['connection', 'database', 'table']);
      dbManager.assertModuleEnabled();
      return (async () => {
        const { connection, driver } = await dbManager.getConnection(args.connection);
        dbManager.requireCapability(contextScopes(context), 'db_read', connection);
        const inspector = new SchemaInspector(driver);
        return run(inspector, connection, driver, requireTable(args), args.database);
      })();
    },
  }));

  tableInspectionTool('db_describe_table', 'Describe a table',
    'Columns, indexes, constraints and status for a table.',
    async (inspector, connection, driver, table) => {
      const columns = await inspector.getColumns(table, connection.config.database);
      if (columns.length === 0) throw new NotFoundException(`Table not found or has no columns: ${table}`);
      const indexes = await inspector.getIndexes(table, connection.config.database);
      const constraints = await inspector.getConstraints(table, connection.config.database);
      const status = await inspector.getTableStatus(table, connection.config.database);
      return { connection: connection.name, table, columns, indexes, constraints, status };
    });

  tableInspectionTool('db_get_columns', 'Get table columns',
    'Column metadata for a table.',
    async (inspector, connection, driver, table) => {
      const columns = await inspector.getColumns(table, connection.config.database);
      if (columns.length === 0) throw new NotFoundException(`Table not found or has no columns: ${table}`);
      return { connection: connection.name, table, columns };
    });

  tableInspectionTool('db_get_indexes', 'Get table indexes',
    'Index metadata for a table.',
    async (inspector, connection, driver, table) => {
      const indexes = await inspector.getIndexes(table, connection.config.database);
      return { connection: connection.name, table, indexes };
    });

  tableInspectionTool('db_get_foreign_keys', 'Get table foreign keys',
    'Foreign keys of a table with local/referenced columns and rules.',
    async (inspector, connection, driver, table) => {
      const foreignKeys = await inspector.getForeignKeys(table, connection.config.database);
      return { connection: connection.name, table, foreign_keys: foreignKeys };
    });

  tableInspectionTool('db_get_constraints', 'Get table constraints',
    'Constraints of a table (primary key, unique, foreign keys).',
    async (inspector, connection, driver, table) => {
      const constraints = await inspector.getConstraints(table, connection.config.database);
      return { connection: connection.name, table, constraints };
    });

  tableInspectionTool('db_get_table_status', 'Get table status',
    'Engine, row counts, sizes and auto-increment status of a table.',
    async (inspector, connection, driver, table) => {
      const status = await inspector.getTableStatus(table, connection.config.database);
      if (status === null) throw new NotFoundException(`Table not found: ${table}`);
      return { connection: connection.name, table, status };
    });

  tableInspectionTool('db_get_table_relationships', 'Get table relationships',
    'Outgoing and incoming foreign-key relationships of a table.',
    async (inspector, connection, driver, table) => {
      const relationships = await inspector.getRelationships(table, connection.config.database);
      return { connection: connection.name, table, relationships };
    });

  /* ------------------------- Query / records (5) ---------------------------- */

  register(defineTool({
    name: 'db_execute_query',
    title: 'Execute a single SQL statement',
    description: 'Execute exactly one SQL statement. SELECT/SHOW/DESCRIBE/EXPLAIN run directly under db_read with row/byte caps. Write statements require the matching capability and, when configured, two-phase confirmation; destructive kinds always return a confirmation preview.',
    inputSchema: Schema.object({
      connection: Schema.nullableString('Connection name.', 64),
      sql: Schema.string('Single SQL statement (max 8000 bytes).', 1, 8000),
      params: Schema.stringList('Bound parameter values (max 100).', 100),
      limit: Schema.integer('Row cap for read statements.', 1, null),
      offset: Schema.integer('Offset for read statements.', 0, null),
    }, ['sql']),
    requiredScopes: ['db_read'],
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false },
    execute(args, context) {
      Input.assertKnown(args, ['connection', 'sql', 'params', 'limit', 'offset']);
      dbManager.assertModuleEnabled();
      const paramsRaw = args.params === undefined || args.params === null ? [] : args.params;
      if (!Array.isArray(paramsRaw)) throw new ValidationException('params must be an array of scalars.');
      if (paramsRaw.length > 100) throw new ValidationException('params accepts at most 100 values.');
      const limit = Input.nullableInt(args, 'limit', 1, rowsMax());
      const requireConfirmation = config.get('database.require_confirmation_for_destructive') === true;
      return (async () => {
        const result = await dbManager.executeQuery({
          connectionName: args.connection,
          sql: Input.requiredString(args, 'sql', 8000, 1),
          params: paramsRaw,
          tokenScopes: contextScopes(context),
          tokenId: context?.token_id ?? null,
          requireConfirmation,
          confirmation,
        });
        if (result && result.confirmation_required === true) return result;
        if (result && Array.isArray(result.rows)) {
          const capped = limit !== null ? result.rows.slice(0, limit) : result.rows;
          return { ...result, rows: capped, row_count: capped.length };
        }
        return result;
      })();
    },
  }));

  register(defineTool({
    name: 'db_get_records',
    title: 'Get records from a table',
    description: 'Parameterized SELECT of a table with column selection, structured where filters, ordering and limit/offset (or page/limit pagination).',
    inputSchema: Schema.object({
      connection: Schema.nullableString('Connection name.', 64),
      database: Schema.nullableString('Optional schema selector (MySQL).', 255),
      table: Schema.string('Table name.', 1, 255),
      columns: Schema.stringList('Selectable columns; "*" accepted only as the sole entry.', 200),
      where: Schema.object({}),
      order_by: Schema.stringList('Order entries like "column" or "column DESC" (max 20).', 20),
      limit: Schema.integer('Rows per page (bounded).', 1, null),
      offset: Schema.integer('Offset.', 0, null),
      page: Schema.integer('1-based page (when offset omitted).', 1, 100000),
    }, ['table']),
    requiredScopes: ['db_read'],
    annotations: { readOnlyHint: true },
    execute(args, context) {
      Input.assertKnown(args, ['connection', 'database', 'table', 'columns', 'where', 'order_by', 'limit', 'offset', 'page']);
      dbManager.assertModuleEnabled();
      const table = requireTable(args);
      return (async () => {
        const { connection, driver } = await dbManager.getConnection(args.connection);
        dbManager.requireCapability(contextScopes(context), 'db_read', connection);
        const builder = new SqlBuilder(connection.config.driver);
        const where = builder.where(args.where);
        if ((args.where === undefined || args.where === null || Object.keys(args.where).length === 0) === false && where.sql === '') {
          throw new ValidationException('where must be a non-empty object when provided.');
        }
        const orderBy = builder.orderBy(args.order_by);
        const columnList = builder.columns(args.columns);
        const tableRef = builder.table(table, args.database);
        const { limit, offset } = parsePagination(args, config);
        const sql = `SELECT ${columnList} FROM ${tableRef}${where.sql ? ` ${where.sql}` : ''}${orderBy ? ` ${orderBy}` : ''} LIMIT ${limit} OFFSET ${offset}`;
        const result = await dbManager.runCappedQuery(driver, sql, where.params);
        const countResult = await dbManager.runCappedQuery(driver, `SELECT COUNT(*) AS __total__ FROM ${tableRef}${where.sql ? ` ${where.sql}` : ''}`, where.params);
        return {
          connection: connection.name,
          table,
          columns: result.columns,
          rows: result.rows,
          row_count: result.rows.length,
          total: countResult.rows[0]?.__total__ ?? null,
          limit,
          offset,
          truncated: result.truncated,
        };
      })();
    },
  }));

  register(defineTool({
    name: 'db_count_records',
    title: 'Count records in a table',
    description: 'COUNT(*) of a table with structured where filters.',
    inputSchema: Schema.object({
      connection: Schema.nullableString('Connection name.', 64),
      database: Schema.nullableString('Optional schema selector (MySQL).', 255),
      table: Schema.string('Table name.', 1, 255),
      where: Schema.object({}),
    }, ['table']),
    requiredScopes: ['db_read'],
    annotations: { readOnlyHint: true },
    execute(args, context) {
      Input.assertKnown(args, ['connection', 'database', 'table', 'where']);
      dbManager.assertModuleEnabled();
      const table = requireTable(args);
      return (async () => {
        const { connection, driver } = await dbManager.getConnection(args.connection);
        dbManager.requireCapability(contextScopes(context), 'db_read', connection);
        const builder = new SqlBuilder(connection.config.driver);
        const where = builder.where(args.where);
        const tableRef = builder.table(table, args.database);
        const result = await dbManager.runCappedQuery(driver, `SELECT COUNT(*) AS __count__ FROM ${tableRef}${where.sql ? ` ${where.sql}` : ''}`, where.params);
        return { connection: connection.name, table, count: result.rows[0]?.__count__ ?? null };
      })();
    },
  }));

  register(defineTool({
    name: 'db_search_records',
    title: 'Search records in a table',
    description: 'LIKE %term% search across the listed columns (or all columns when omitted), with !-escaped wildcards and an explicit ESCAPE clause.',
    inputSchema: Schema.object({
      connection: Schema.nullableString('Connection name.', 64),
      database: Schema.nullableString('Optional schema selector (MySQL).', 255),
      table: Schema.string('Table name.', 1, 255),
      term: Schema.string('Search term (1-500 bytes).', 1, 500),
      columns: Schema.stringList('Columns to search; omit to search all.', 200),
      limit: Schema.integer('Rows per page (bounded).', 1, null),
      offset: Schema.integer('Offset.', 0, null),
    }, ['table', 'term']),
    requiredScopes: ['db_read'],
    annotations: { readOnlyHint: true },
    execute(args, context) {
      Input.assertKnown(args, ['connection', 'database', 'table', 'term', 'columns', 'limit', 'offset']);
      dbManager.assertModuleEnabled();
      const table = requireTable(args);
      return (async () => {
        const { connection, driver } = await dbManager.getConnection(args.connection);
        dbManager.requireCapability(contextScopes(context), 'db_read', connection);
        const builder = new SqlBuilder(connection.config.driver);
        const tableRef = builder.table(table, args.database);
        let searchColumns;
        if (args.columns === undefined || args.columns === null || (Array.isArray(args.columns) && args.columns.length === 0)) {
          const cols = await driver.query(`SELECT * FROM ${tableRef} LIMIT 1`, []);
          searchColumns = cols.columns.length > 0 ? cols.columns : (cols.rows[0] ? Object.keys(cols.rows[0]) : []);
          if (searchColumns.length === 0) throw new NotFoundException(`Table not found or has no columns: ${table}`);
        } else {
          searchColumns = args.columns.map((c) => String(c));
        }
        const term = Input.requiredString(args, 'term', 500, 1);
        const escaped = likeEscaped(term);
        const clauses = searchColumns.map((column) => `${quoteIdent(column, connection.config.driver)} LIKE ? ESCAPE '!'`);
        const params = searchColumns.map(() => `%${escaped}%`);
        const { limit, offset } = parsePagination(args, config);
        const sql = `SELECT * FROM ${tableRef} WHERE (${clauses.join(' OR ')}) LIMIT ${limit} OFFSET ${offset}`;
        const result = await dbManager.runCappedQuery(driver, sql, params);
        return {
          connection: connection.name,
          table,
          term,
          columns: result.columns,
          rows: result.rows,
          row_count: result.rows.length,
          limit,
          offset,
          truncated: result.truncated,
        };
      })();
    },
  }));

  register(defineTool({
    name: 'db_explain_query',
    title: 'Explain a SELECT query',
    description: 'EXPLAIN (MySQL) / EXPLAIN QUERY PLAN (SQLite) of a SELECT (including WITH ... SELECT); non-SELECT input is rejected.',
    inputSchema: Schema.object({
      connection: Schema.nullableString('Connection name.', 64),
      sql: Schema.string('Single SELECT statement (max 8000 bytes).', 1, 8000),
      params: Schema.stringList('Bound parameter values (max 100).', 100),
    }, ['sql']),
    requiredScopes: ['db_read'],
    annotations: { readOnlyHint: true },
    execute(args, context) {
      Input.assertKnown(args, ['connection', 'sql', 'params']);
      dbManager.assertModuleEnabled();
      return (async () => {
        const { connection, driver } = await dbManager.getConnection(args.connection);
        dbManager.requireCapability(contextScopes(context), 'db_read', connection);
        const sqlText = Input.requiredString(args, 'sql', 8000, 1);
        const classified = classify(sqlText);
        if (classified.kind !== 'SELECT' && classified.kind !== 'EXPLAIN') {
          throw new ValidationException('db_explain_query only accepts SELECT statements.');
        }
        const isMysql = connection.config.driver === 'mysql' || connection.config.driver === 'maria';
        const explainSql = isMysql ? `EXPLAIN ${sqlText}` : `EXPLAIN QUERY PLAN ${sqlText}`;
        const paramsRaw = Array.isArray(args.params) ? args.params : [];
        const result = await dbManager.runCappedQuery(driver, explainSql, paramsRaw);
        return { connection: connection.name, explain: result.rows, truncated: result.truncated };
      })();
    },
  }));

  /* --------------------------- Mutations (7) -------------------------------- */

  register(defineTool({
    name: 'db_insert_record',
    title: 'Insert a record',
    description: 'Insert one row into a table with bound values. Returns inserted and last_insert_id.',
    inputSchema: Schema.object({
      connection: Schema.nullableString('Connection name.', 64),
      database: Schema.nullableString('Optional schema selector (MySQL).', 255),
      table: Schema.string('Table name.', 1, 255),
      values: Schema.object(),
    }, ['table', 'values']),
    requiredScopes: ['db_write'],
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false },
    execute(args, context) {
      Input.assertKnown(args, ['connection', 'database', 'table', 'values']);
      dbManager.assertModuleEnabled();
      const table = requireTable(args);
      const values = args.values;
      if (values === null || typeof values !== 'object' || Array.isArray(values) || Object.keys(values).length === 0) {
        throw new ValidationException('values must be a non-empty object of column -> value.');
      }
      return (async () => {
        const { connection, driver } = await dbManager.getConnection(args.connection);
        dbManager.requireCapability(contextScopes(context), 'db_write', connection, { mutating: true });
        const builder = new SqlBuilder(connection.config.driver);
        const columns = Object.keys(values);
        for (const column of columns) {
          if (typeof values[column] === 'object' && values[column] !== null) {
            throw new ValidationException(`values.${column} must be a scalar.`);
          }
        }
        const tableRef = builder.table(table, args.database);
        const sql = `INSERT INTO ${tableRef} (${columns.map((c) => quoteIdent(c, connection.config.driver)).join(', ')}) VALUES (${columns.map(() => '?').join(', ')})`;
        const exec = await driver.execute(sql, columns.map((c) => values[c]));
        dbManager.audit.record('db.mutation', {
          action: 'INSERT', connection: connection.name, table, affected: exec.affected,
        }, 'info');
        return { connection: connection.name, table, inserted: exec.affected, last_insert_id: exec.insertId };
      })();
    },
  }));

  register(defineTool({
    name: 'db_update_record',
    title: 'Update records',
    description: 'Update matching rows with bound values and a non-empty structured where filter. Returns updated count.',
    inputSchema: Schema.object({
      connection: Schema.nullableString('Connection name.', 64),
      database: Schema.nullableString('Optional schema selector (MySQL).', 255),
      table: Schema.string('Table name.', 1, 255),
      values: Schema.object(),
      where: Schema.object(),
    }, ['table', 'values', 'where']),
    requiredScopes: ['db_write'],
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false },
    execute(args, context) {
      Input.assertKnown(args, ['connection', 'database', 'table', 'values', 'where']);
      dbManager.assertModuleEnabled();
      const table = requireTable(args);
      const values = args.values;
      if (values === null || typeof values !== 'object' || Array.isArray(values) || Object.keys(values).length === 0) {
        throw new ValidationException('values must be a non-empty object of column -> value.');
      }
      if (args.where === null || typeof args.where !== 'object' || Array.isArray(args.where) || Object.keys(args.where).length === 0) {
        throw new ValidationException('Unfiltered updates are refused: where must be a non-empty object.');
      }
      return (async () => {
        const { connection, driver } = await dbManager.getConnection(args.connection);
        dbManager.requireCapability(contextScopes(context), 'db_write', connection, { mutating: true });
        const builder = new SqlBuilder(connection.config.driver);
        const where = builder.where(args.where);
        const tableRef = builder.table(table, args.database);
        const setColumns = Object.keys(values);
        for (const column of setColumns) {
          if (typeof values[column] === 'object' && values[column] !== null) {
            throw new ValidationException(`values.${column} must be a scalar.`);
          }
        }
        const sql = `UPDATE ${tableRef} SET ${setColumns.map((c) => `${quoteIdent(c, connection.config.driver)} = ?`).join(', ')}${where.sql ? ` ${where.sql}` : ''}`;
        const exec = await driver.execute(sql, [...setColumns.map((c) => values[c]), ...where.params]);
        dbManager.audit.record('db.mutation', {
          action: 'UPDATE', connection: connection.name, table, affected: exec.affected,
        }, 'info');
        return { connection: connection.name, table, updated: exec.affected };
      })();
    },
  }));

  register(defineTool({
    name: 'db_delete_record',
    title: 'Delete records (two-phase)',
    description: 'Prepares a filtered DELETE and returns a confirmation preview; nothing is deleted until db_confirm_operation with the challenge.',
    inputSchema: Schema.object({
      connection: Schema.nullableString('Connection name.', 64),
      database: Schema.nullableString('Optional schema selector (MySQL).', 255),
      table: Schema.string('Table name.', 1, 255),
      where: Schema.object(),
    }, ['table', 'where']),
    requiredScopes: ['db_delete'],
    annotations: { readOnlyHint: false, destructiveHint: true, idempotentHint: false },
    execute(args, context) {
      Input.assertKnown(args, ['connection', 'database', 'table', 'where']);
      dbManager.assertModuleEnabled();
      const table = requireTable(args);
      if (args.where === null || typeof args.where !== 'object' || Array.isArray(args.where) || Object.keys(args.where).length === 0) {
        throw new ValidationException('Unfiltered deletes are refused: where must be a non-empty object.');
      }
      return (async () => {
        const { connection } = await dbManager.getConnection(args.connection);
        dbManager.requireCapability(contextScopes(context), 'db_delete', connection, { mutating: true });
        const builder = new SqlBuilder(connection.config.driver);
        const where = builder.where(args.where);
        const tableRef = builder.table(table, args.database);
        let affectedEstimate = null;
        try {
          const count = await dbManager.runCappedQuery(await dbManager.getConnection(args.connection).then((c) => c.driver),
            `SELECT COUNT(*) AS __n__ FROM ${tableRef}${where.sql ? ` ${where.sql}` : ''}`, where.params);
          affectedEstimate = count.rows[0]?.__n__ ?? null;
        } catch { /* estimate optional */ }
        const sql = `DELETE FROM ${tableRef}${where.sql ? ` ${where.sql}` : ''}`;
        return confirmation.prepare(context?.token_id ?? null, {
          type: 'delete_record',
          operation: 'DELETE',
          connection: connection.name,
          table,
          statements: [{ sql, params: where.params }],
          preview: {
            operation: 'DELETE',
            sql,
            affected_estimate: affectedEstimate,
            consequences: [`Deletes up to ${affectedEstimate ?? '?'} matching row(s) from ${table}. This cannot be undone.`],
          },
        });
      })();
    },
  }));

  register(defineTool({
    name: 'db_create_table',
    title: 'Create a table',
    description: 'Create a table from validated column definitions. Plain creation executes directly; drop_if_exists=true prepares DROP TABLE IF EXISTS + CREATE TABLE and requires confirmation.',
    inputSchema: Schema.object({
      connection: Schema.nullableString('Connection name.', 64),
      database: Schema.nullableString('Optional schema selector (MySQL).', 255),
      table: Schema.string('Table name.', 1, 255),
      columns: Schema.stringList('Column definitions (JSON strings), 1-50.', 50),
      if_not_exists: Schema.boolean('Add IF NOT EXISTS.', false),
      drop_if_exists: Schema.boolean('Drop the table first (requires confirmation).', false),
    }, ['table', 'columns']),
    requiredScopes: ['db_schema'],
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false },
    execute(args, context) {
      Input.assertKnown(args, ['connection', 'database', 'table', 'columns', 'if_not_exists', 'drop_if_exists']);
      dbManager.assertModuleEnabled();
      const table = requireTable(args);
      if (!Array.isArray(args.columns) || args.columns.length === 0 || args.columns.length > 50) {
        throw new ValidationException('columns must contain 1-50 column definitions.');
      }
      return (async () => {
        const { connection, driver } = await dbManager.getConnection(args.connection);
        dbManager.requireCapability(contextScopes(context), 'db_schema', connection, { mutating: true });
        const isMysql = connection.config.driver === 'mysql' || connection.config.driver === 'maria';
        const defs = args.columns.map((raw) => {
          if (typeof raw === 'string') {
            try { return JSON.parse(raw); } catch {
              throw new ValidationException('Each column definition must be an object or JSON string.');
            }
          }
          return raw;
        }).map((def) => validateColumnDefinition(def, connection.config.driver));
        const builder = new SqlBuilder(connection.config.driver);
        const tableRef = builder.table(table, args.database);
        const createSql = `CREATE TABLE${args.if_not_exists === true && !isMysql ? ' IF NOT EXISTS' : isMysql && args.if_not_exists === true ? ' IF NOT EXISTS' : ''} ${tableRef} (\n  ${defs.map((d) => renderColumnDefinition(d, connection.config.driver)).join(',\n  ')}\n)`;
        if (args.drop_if_exists === true) {
          const dropSql = `DROP TABLE IF EXISTS ${tableRef}`;
          return confirmation.prepare(context?.token_id ?? null, {
            type: 'create_table_drop',
            operation: 'CREATE',
            connection: connection.name,
            table,
            statements: [{ sql: dropSql, params: [] }, { sql: createSql, params: [] }],
            preview: {
              operation: 'DROP+CREATE',
              sql: `${dropSql};\n${createSql};`,
              affected_estimate: null,
              consequences: [`Drops the existing table ${table} if present, then recreates it. Data in the old table is lost.`],
            },
          });
        }
        const exec = await driver.execute(createSql, []);
        dbManager.audit.record('db.mutation', {
          action: 'CREATE_TABLE', connection: connection.name, table, affected: exec.affected,
        }, 'info');
        return { connection: connection.name, table, created: true, sql: createSql };
      })();
    },
  }));

  register(defineTool({
    name: 'db_alter_table',
    title: 'Alter a table',
    description: 'Add columns or rename a table (executes directly); dropping columns is destructive and returns a confirmation preview.',
    inputSchema: Schema.object({
      connection: Schema.nullableString('Connection name.', 64),
      database: Schema.nullableString('Optional schema selector (MySQL).', 255),
      table: Schema.string('Table name.', 1, 255),
      add_columns: Schema.stringList('Column definitions to add (JSON strings), max 50.', 50),
      drop_columns: Schema.stringList('Column names to drop (destructive, requires confirmation).', 50),
      rename_table: Schema.nullableString('New table name.', 255),
    }, ['table']),
    requiredScopes: ['db_schema'],
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false },
    execute(args, context) {
      Input.assertKnown(args, ['connection', 'database', 'table', 'add_columns', 'drop_columns', 'rename_table']);
      dbManager.assertModuleEnabled();
      const table = requireTable(args);
      return (async () => {
        const { connection, driver } = await dbManager.getConnection(args.connection);
        dbManager.requireCapability(contextScopes(context), 'db_schema', connection, { mutating: true });
        const builder = new SqlBuilder(connection.config.driver);
        const isMysql = connection.config.driver === 'mysql' || connection.config.driver === 'maria';
        const tableRef = builder.table(table, args.database);
        const addColumns = (args.add_columns ?? []).map((raw) => {
          if (typeof raw === 'string') {
            try { return JSON.parse(raw); } catch {
              throw new ValidationException('Each column definition must be an object or JSON string.');
            }
          }
          return raw;
        }).map((def) => validateColumnDefinition(def, connection.config.driver));
        const dropColumns = args.drop_columns ?? [];
        const rename = Input.nullableString(args, 'rename_table', 255);

        if (dropColumns.length > 0) {
          const statements = dropColumns.map((column) => ({
            sql: `ALTER TABLE ${tableRef} DROP COLUMN ${quoteIdent(String(column), connection.config.driver)}`,
            params: [],
          }));
          return confirmation.prepare(context?.token_id ?? null, {
            type: 'alter_table_drop',
            operation: 'ALTER',
            connection: connection.name,
            table,
            statements,
            preview: {
              operation: 'ALTER',
              sql: statements.map((s) => `${s.sql};`).join('\n'),
              affected_estimate: null,
              consequences: [`Drops column(s) ${dropColumns.join(', ')} from ${table}. Data in those columns is lost.`],
            },
          });
        }

        const statements = [];
        if (addColumns.length > 0) {
          statements.push({
            sql: `ALTER TABLE ${tableRef} ADD COLUMN ${renderColumnDefinition(addColumns[0], connection.config.driver)}`,
            params: [],
          });
        }
        if (rename) {
          if (!/^[A-Za-z_][A-Za-z0-9_$]*$/.test(rename)) throw new ValidationException(`Invalid new table name: ${rename}`);
          statements.push({
            sql: isMysql
              ? `RENAME TABLE ${tableRef} TO ${quoteIdent(rename, 'mysql')}`
              : `ALTER TABLE ${tableRef} RENAME TO ${quoteIdent(rename, 'sqlite')}`,
            params: [],
          });
        }
        if (statements.length === 0) {
          throw new ValidationException('db_alter_table requires add_columns, drop_columns, or rename_table.');
        }
        let affected = 0;
        for (const statement of statements) {
          const exec = await driver.execute(statement.sql, statement.params);
          affected += exec.affected ?? 0;
        }
        dbManager.audit.record('db.mutation', {
          action: 'ALTER_TABLE', connection: connection.name, table, affected,
        }, 'info');
        return { connection: connection.name, table, altered: true, statements: statements.map((s) => s.sql) };
      })();
    },
  }));

  register(defineTool({
    name: 'db_truncate_table',
    title: 'Truncate a table (two-phase)',
    description: 'Prepares truncation (TRUNCATE TABLE on MySQL, DELETE FROM on SQLite) and returns a confirmation preview; nothing happens until db_confirm_operation.',
    inputSchema: Schema.object({
      connection: Schema.nullableString('Connection name.', 64),
      database: Schema.nullableString('Optional schema selector (MySQL).', 255),
      table: Schema.string('Table name.', 1, 255),
    }, ['table']),
    requiredScopes: ['db_delete'],
    annotations: { readOnlyHint: false, destructiveHint: true, idempotentHint: false },
    execute(args, context) {
      Input.assertKnown(args, ['connection', 'database', 'table']);
      dbManager.assertModuleEnabled();
      const table = requireTable(args);
      return (async () => {
        const { connection, driver } = await dbManager.getConnection(args.connection);
        dbManager.requireCapability(contextScopes(context), 'db_delete', connection, { mutating: true });
        const builder = new SqlBuilder(connection.config.driver);
        const tableRef = builder.table(table, args.database);
        const isMysql = connection.config.driver === 'mysql' || connection.config.driver === 'maria';
        const sql = isMysql ? `TRUNCATE TABLE ${tableRef}` : `DELETE FROM ${tableRef}`;
        let affectedEstimate = null;
        try {
          const count = await dbManager.runCappedQuery(driver, `SELECT COUNT(*) AS __n__ FROM ${tableRef}`, []);
          affectedEstimate = count.rows[0]?.__n__ ?? null;
        } catch { /* estimate optional */ }
        return confirmation.prepare(context?.token_id ?? null, {
          type: 'truncate_table',
          operation: 'TRUNCATE',
          connection: connection.name,
          table,
          statements: [{ sql, params: [] }],
          preview: {
            operation: 'TRUNCATE',
            sql,
            affected_estimate: affectedEstimate,
            consequences: [`Removes all rows from ${table}${affectedEstimate !== null ? ` (about ${affectedEstimate} rows)` : ''}. This cannot be undone.`],
          },
        });
      })();
    },
  }));

  register(defineTool({
    name: 'db_drop_table',
    title: 'Drop a table (two-phase)',
    description: 'Prepares DROP TABLE and returns a confirmation preview. The drop capability is off by default (permissions.database.drop / per-connection drop).',
    inputSchema: Schema.object({
      connection: Schema.nullableString('Connection name.', 64),
      database: Schema.nullableString('Optional schema selector (MySQL).', 255),
      table: Schema.string('Table name.', 1, 255),
      if_exists: Schema.boolean('Add IF EXISTS.', false),
    }, ['table']),
    requiredScopes: ['db_drop'],
    annotations: { readOnlyHint: false, destructiveHint: true, idempotentHint: false },
    execute(args, context) {
      Input.assertKnown(args, ['connection', 'database', 'table', 'if_exists']);
      dbManager.assertModuleEnabled();
      const table = requireTable(args);
      return (async () => {
        const { connection } = await dbManager.getConnection(args.connection);
        dbManager.requireCapability(contextScopes(context), 'db_drop', connection, { mutating: true });
        const builder = new SqlBuilder(connection.config.driver);
        const tableRef = builder.table(table, args.database);
        const sql = `DROP TABLE${args.if_exists === true ? ' IF EXISTS' : ''} ${tableRef}`;
        return confirmation.prepare(context?.token_id ?? null, {
          type: 'drop_table',
          operation: 'DROP',
          connection: connection.name,
          table,
          statements: [{ sql, params: [] }],
          preview: {
            operation: 'DROP',
            sql,
            affected_estimate: null,
            consequences: [`Drops the table ${table} and all of its data. This cannot be undone.`],
          },
        });
      })();
    },
  }));

  /* ---------------------- Confirmation lifecycle (2) ------------------------ */

  register(defineTool({
    name: 'db_confirm_operation',
    title: 'Confirm a destructive database operation',
    description: 'Confirm and execute a prepared destructive operation after explicit user approval. Requires operation_id and challenge from the preparation tool. Single-use, time-limited and token-bound.',
    inputSchema: Schema.object({
      operation_id: Schema.string('Operation id from the preparation preview (32 hex).', 32, 32),
      challenge: Schema.string('Challenge from the preparation preview (32-96 chars).', 32, 96),
    }, ['operation_id', 'challenge']),
    requiredScopes: ['db_read'],
    annotations: { readOnlyHint: false, destructiveHint: true, idempotentHint: false },
    execute(args, context) {
      Input.assertKnown(args, ['operation_id', 'challenge']);
      dbManager.assertModuleEnabled();
      const operationId = Input.requiredString(args, 'operation_id', 32, 32);
      const challenge = Input.requiredString(args, 'challenge', 96, 32);
      return (async () => {
        const claimed = confirmation.claim(operationId, challenge, context?.token_id ?? null);
        if (claimed.reason !== null) {
          dbManager.audit.record('db.confirmation.rejected', {
            token_id: context?.token_id ?? null,
            operation_id: operationId,
            reason: claimed.reason,
          }, 'warning');
          throw new ValidationException('Unknown or already executed confirmation operation.');
        }
        dbManager.revalidateOperation(claimed.record, contextScopes(context));
        return dbManager.executeConfirmed(claimed.record);
      })();
    },
  }));

  register(defineTool({
    name: 'db_cancel_operation',
    title: 'Cancel a pending database operation',
    description: 'Cancel a prepared destructive operation (owner token only). Returns cancelled true/false.',
    inputSchema: Schema.object({
      operation_id: Schema.string('Operation id (32 hex).', 32, 32),
    }, ['operation_id']),
    requiredScopes: ['db_read'],
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false },
    execute(args, context) {
      Input.assertKnown(args, ['operation_id']);
      dbManager.assertModuleEnabled();
      const operationId = Input.requiredString(args, 'operation_id', 32, 32);
      const cancelled = confirmation.cancel(operationId, context?.token_id ?? null);
      return { operation_id: operationId, cancelled };
    },
  }));

  /* ------------------------------ Export (3) -------------------------------- */

  register(defineTool({
    name: 'db_export_table',
    title: 'Export a table',
    description: 'Streamed CSV/SQL export of a table into database.export_directory. Returns the generated basename (never a full path), rows, columns and size. Exceeding database.max_export_size aborts and deletes the partial file.',
    inputSchema: Schema.object({
      connection: Schema.nullableString('Connection name.', 64),
      database: Schema.nullableString('Optional schema selector (MySQL).', 255),
      table: Schema.string('Table name.', 1, 255),
      format: Schema.string('Export format: csv (default) or sql.', 3, 3, { enum: ['csv', 'sql'] }),
      where: Schema.object({}),
      order_by: Schema.stringList('Order entries (max 20).', 20),
      limit: Schema.integer('Row limit.', 1, null),
    }, ['table']),
    requiredScopes: ['db_export'],
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false },
    execute(args, context) {
      Input.assertKnown(args, ['connection', 'database', 'table', 'format', 'where', 'order_by', 'limit']);
      dbManager.assertModuleEnabled();
      const table = requireTable(args);
      const format = Input.optionalString(args, 'format', 'csv', 3);
      if (format !== 'csv' && format !== 'sql') throw new ValidationException('format must be csv or sql.');
      return (async () => {
        const { connection, driver } = await dbManager.getConnection(args.connection);
        dbManager.requireCapability(contextScopes(context), 'db_export', connection);
        const builder = new SqlBuilder(connection.config.driver);
        const where = builder.where(args.where);
        const orderBy = builder.orderBy(args.order_by);
        const limitRaw = Input.nullableInt(args, 'limit', 1, null);
        const limit = limitRaw === null ? null : Math.min(limitRaw, config.get('database.max_export_rows', rowsMax() * 100));
        const result = await exporter.exportTable(driver, {
          table,
          database: args.database,
          whereClause: where.sql,
          whereParams: where.params,
          orderBy,
          format,
          limit,
        });
        dbManager.audit.record('db.export', {
          table, format, connection: connection.name, rows: result.rows, size: result.size_bytes,
        }, 'info');
        return { connection: connection.name, table, format, ...result };
      })();
    },
  }));

  register(defineTool({
    name: 'db_export_database',
    title: 'Export a database/schema',
    description: 'Export every table (refuses when the database has more tables than max_tables, 1-50). Total size is checked cumulatively against database.max_export_size; an overflow removes all files written in that run.',
    inputSchema: Schema.object({
      connection: Schema.nullableString('Connection name.', 64),
      database: Schema.nullableString('Optional schema selector (MySQL).', 255),
      format: Schema.string('Export format: csv or sql (default csv).', 3, 3, { enum: ['csv', 'sql'] }),
      max_tables: Schema.integer('Maximum tables to export (1-50).', 1, 50, { default: 50 }),
    }),
    requiredScopes: ['db_export'],
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false },
    execute(args, context) {
      Input.assertKnown(args, ['connection', 'database', 'format', 'max_tables']);
      dbManager.assertModuleEnabled();
      const format = Input.optionalString(args, 'format', 'csv', 3);
      if (format !== 'csv' && format !== 'sql') throw new ValidationException('format must be csv or sql.');
      const maxTables = Input.optionalInt(args, 'max_tables', 50, 1, 50);
      return (async () => {
        const { connection, driver } = await dbManager.getConnection(args.connection);
        dbManager.requireCapability(contextScopes(context), 'db_export', connection);
        const inspector = new SchemaInspector(driver);
        const tables = (await inspector.listTables(args.database)).map((t) => t.name ?? t.table_name);
        if (tables.length > maxTables) {
          throw new ValidationException(`Database has ${tables.length} tables, exceeding max_tables (${maxTables}).`);
        }
        const files = [];
        let totalRows = 0;
        const written = [];
        try {
          for (const table of tables) {
            const result = await exporter.exportTable(driver, {
              table, database: args.database, whereClause: '', whereParams: [], orderBy: '', format, limit: null,
            });
            files.push(result.file);
            totalRows += result.rows;
            written.push(result.file);
          }
        } catch (err) {
          for (const file of written) {
            try { fs.unlinkSync(path.join(exporter.directory(), file)); } catch { /* ok */ }
          }
          throw err;
        }
        dbManager.audit.record('db.export', {
          format, connection: connection.name, rows: totalRows, files: files.length,
        }, 'info');
        return { connection: connection.name, database: args.database ?? connection.config.database ?? null, format, tables, rows: totalRows, files };
      })();
    },
  }));

  register(defineTool({
    name: 'db_get_export_status',
    title: 'List database exports',
    description: 'List generated export files (basename, size, modified time) and the total count.',
    inputSchema: Schema.object({}),
    requiredScopes: ['db_export'],
    annotations: { readOnlyHint: true },
    execute(args) {
      Input.assertKnown(args, []);
      dbManager.assertModuleEnabled();
      return exporter.status();
    },
  }));
}
