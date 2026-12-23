/**
 * Database drivers: SQLite via the built-in node:sqlite module; MySQL/MariaDB
 * via the optional mysql2 package (auto-detected at runtime). All statements
 * run as prepared statements with typed binding.
 */
import fs from 'node:fs';
import path from 'node:path';
import { DatabaseException, ValidationException } from '../errors.js';

let sqliteModuleCache = null;
async function getSqliteModule() {
  if (sqliteModuleCache === null) {
    sqliteModuleCache = await import('node:sqlite').then((m) => m).catch(() => null);
  }
  return sqliteModuleCache;
}

let mysql2ModuleCache = null;
async function getMysql2Module() {
  if (mysql2ModuleCache === null) {
    try {
      const imported = await import('mysql2/promise');
      mysql2ModuleCache = imported.default ?? imported;
    } catch {
      mysql2ModuleCache = null;
    }
  }
  return mysql2ModuleCache;
}

export async function driverAvailable(driver) {
  if (driver === 'sqlite') return (await getSqliteModule()) !== null;
  if (driver === 'mysql' || driver === 'maria') return (await getMysql2Module()) !== null;
  return false;
}

export class SqliteDriver {
  constructor(connConfig) {
    this.connConfig = connConfig;
    this.db = null;
    this.driver = 'sqlite';
  }

  async connect() {
    const mod = await getSqliteModule();
    if (!mod) throw new DatabaseException('SQLite support requires node:sqlite (Node >= 22.5).');
    const file = this.connConfig.dsn && this.connConfig.dsn !== ''
      ? this.connConfig.dsn.replace(/^sqlite:\??/, '')
      : this.connConfig.database;
    if (!file || file === ':memory:') {
      this.db = new mod.DatabaseSync(file === ':memory:' ? ':memory:' : file);
    } else {
      const absolute = path.isAbsolute(file) ? file : path.resolve(process.cwd(), file);
      fs.mkdirSync(path.dirname(absolute), { recursive: true });
      this.db = new mod.DatabaseSync(absolute);
    }
    try { this.db.exec('PRAGMA foreign_keys = ON'); } catch { /* ok */ }
    return this;
  }

  async query(sql, params, { maxRows = null } = {}) {
    const stmt = this.db.prepare(sql);
    let rows;
    try {
      rows = stmt.all(...params);
    } catch (e) {
      // Statements without result sets
      if (/no result/i.test(e.message)) {
        const run = stmt.run(...params);
        return { rows: [], columns: [], affected: run.changes ?? 0, insertId: run.lastInsertRowid ?? null, truncated: false };
      }
      throw new DatabaseException(sanitizeSqliteError(e.message));
    }
    const columns = rows.length > 0 ? Object.keys(rows[0]) : [];
    let truncated = false;
    if (maxRows !== null && rows.length > maxRows) { rows = rows.slice(0, maxRows); truncated = true; }
    return { rows, columns, affected: 0, insertId: null, truncated };
  }

  async execute(sql, params) {
    const stmt = this.db.prepare(sql);
    try {
      const run = stmt.run(...params);
      return { affected: run.changes ?? 0, insertId: run.lastInsertRowid ?? null };
    } catch (e) {
      throw new DatabaseException(sanitizeSqliteError(e.message));
    }
  }

  async transaction(statements) {
    this.db.exec('BEGIN');
    try {
      let affected = 0;
      let insertId = null;
      for (const { sql, params } of statements) {
        const stmt = this.db.prepare(sql);
        const run = stmt.run(...(params ?? []));
        affected += run.changes ?? 0;
        if (run.lastInsertRowid !== undefined && run.lastInsertRowid !== null) insertId = run.lastInsertRowid;
      }
      this.db.exec('COMMIT');
      return { affected, insertId };
    } catch (e) {
      try { this.db.exec('ROLLBACK'); } catch { /* ok */ }
      throw new DatabaseException(sanitizeSqliteError(e.message));
    }
  }

  async close() {
    try { this.db?.close(); } catch { /* ok */ }
    this.db = null;
  }

  async serverInfo(database) {
    const versionRow = this.query('SELECT sqlite_version() AS version', []).then((r) => r.rows[0]);
    const info = await versionRow;
    return {
      engine: 'SQLite',
      version: info?.version ?? null,
      active_database: path.basename(String(database ?? '')),
      charset: 'UTF-8',
      collation: 'BINARY',
      server_timezone: 'n/a',
    };
  }

  async listDatabases() { return []; }
}

function sanitizeSqliteError(message) {
  return String(message ?? 'SQLite error').slice(0, 300);
}

export class MysqlDriver {
  constructor(connConfig) {
    this.connConfig = connConfig;
    this.pool = null;
    this.driver = connConfig.driver === 'maria' ? 'maria' : 'mysql';
  }

  async connect() {
    const mysql = await getMysql2Module();
    if (!mysql) {
      throw new DatabaseException('MySQL/MariaDB support requires the optional "mysql2" package (npm install mysql2).');
    }
    try {
      this.pool = mysql.createPool({
        host: this.connConfig.host,
        port: this.connConfig.port || 3306,
        user: this.connConfig.username,
        password: this.connConfig.password,
        database: this.connConfig.database || undefined,
        charset: this.connConfig.charset,
        connectTimeout: (this.connConfig.timeout_seconds || 5) * 1000,
        connectionLimit: 2,
        namedPlaceholders: false,
        supportBigNumbers: true,
        multipleStatements: false,
      });
      await this.pool.query('SELECT 1');
    } catch (e) {
      throw new DatabaseException(sanitizeMysqlError(e));
    }
    return this;
  }

  async query(sql, params, { maxRows = null, maxBytes = null } = {}) {
    let conn;
    try {
      conn = await this.pool.getConnection();
      const [result] = await conn.query({ sql, values: params, timeout: 15000 });
      if (Array.isArray(result)) {
        let rows = result;
        let truncated = false;
        if (maxRows !== null && rows.length > maxRows) { rows = rows.slice(0, maxRows); truncated = true; }
        const columns = rows.length > 0 ? Object.keys(rows[0]) : [];
        return { rows, columns, affected: 0, insertId: null, truncated };
      }
      return { rows: [], columns: [], affected: result.affectedRows ?? 0, insertId: result.insertId ?? null, truncated: false };
    } catch (e) {
      throw new DatabaseException(sanitizeMysqlError(e));
    } finally {
      if (conn) conn.release();
    }
  }

  async execute(sql, params) {
    const { affected, insertId } = await this.query(sql, params);
    return { affected, insertId };
  }

  async transaction(statements) {
    let conn;
    try {
      conn = await this.pool.getConnection();
      await conn.beginTransaction();
      let affected = 0;
      let insertId = null;
      for (const { sql, params } of statements) {
        const [result] = await conn.query({ sql, values: params ?? [] });
        if (!Array.isArray(result)) {
          affected += result.affectedRows ?? 0;
          if (result.insertId) insertId = result.insertId;
        }
      }
      await conn.commit();
      return { affected, insertId };
    } catch (e) {
      if (conn) { try { await conn.rollback(); } catch { /* ok */ } }
      throw new DatabaseException(sanitizeMysqlError(e));
    } finally {
      if (conn) conn.release();
    }
  }

  async close() {
    try { await this.pool?.end(); } catch { /* ok */ }
    this.pool = null;
  }

  async serverInfo(database) {
    const { rows } = await this.query('SELECT VERSION() AS version, DATABASE() AS db, @@character_set_database AS charset, @@collation_database AS collation, @@system_time_zone AS tz', []);
    const row = rows[0] ?? {};
    return {
      engine: this.driver === 'maria' ? 'MariaDB' : 'MySQL',
      version: row.version ?? null,
      active_database: row.db ?? database ?? null,
      charset: row.charset ?? null,
      collation: row.collation ?? null,
      server_timezone: row.tz ?? null,
    };
  }
}

/** Remove credential-looking fragments from driver error messages. */
export function sanitizeMysqlError(error) {
  let message = String(error?.message ?? 'Database error');
  message = message
    .replace(/user\s*'[^']*'/gi, "user '[redacted]'")
    .replace(/password[=:]\s*\S+/gi, 'password=[redacted]')
    .replace(/access denied for user[^,]+/gi, "Access denied for user '[redacted]'")
    .slice(0, 300);
  return message;
}

export async function openConnection(connConfig) {
  if (connConfig.driver === 'sqlite') return new SqliteDriver(connConfig).connect();
  if (connConfig.driver === 'mysql' || connConfig.driver === 'maria') return new MysqlDriver(connConfig).connect();
  throw new ValidationException(`Unsupported database driver: ${connConfig.driver}`);
}
