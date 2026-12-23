/**
 * Schema inspector: databases, tables, views, columns, indexes, foreign keys,
 * constraints, status and relationships. Driver-aware, read-only, identifier
 * quoting and pagination.
 */
import { ValidationException } from '../errors.js';
import { quoteIdent } from './sql.js';

function clipRows(rows, maxBytes, maxCells = 4000) {
  let bytes = 0;
  const out = [];
  let truncated = false;
  for (const row of rows) {
    const safe = {};
    for (const [key, value] of Object.entries(row)) {
      let cell = value;
      if (Buffer.isBuffer(cell)) cell = `[binary ${cell.length} bytes]`;
      else if (typeof cell === 'bigint') cell = String(cell);
      else if (cell instanceof Date) cell = cell.toISOString();
      else if (cell !== null && typeof cell === 'object') cell = JSON.stringify(cell);
      else if (typeof cell === 'string' && cell.length > maxCells) cell = cell.slice(0, maxCells) + '\u2026';
      safe[key] = cell;
    }
    const size = Buffer.byteLength(JSON.stringify(safe) ?? '', 'utf8');
    if (maxBytes !== null && bytes + size > maxBytes) { truncated = true; break; }
    bytes += size;
    out.push(safe);
  }
  return { rows: out, bytes, truncated };
}

export class SchemaInspector {
  constructor(driver) {
    this.driver = driver;
    this.isMysql = driver.driver === 'mysql' || driver.driver === 'maria';
  }

  async listDatabases(database) {
    if (!this.isMysql) {
      return { databases: [database ?? this.driver.connConfig.database ?? 'main'].filter(Boolean) };
    }
    const { rows } = await this.driver.query('SHOW DATABASES', []);
    const system = ['information_schema', 'performance_schema', 'mysql', 'sys'];
    return { databases: rows.map((r) => Object.values(r)[0]).filter((n) => !system.includes(String(n).toLowerCase())) };
  }

  async listTables(database) {
    if (this.isMysql) {
      const db = database ?? this.driver.connConfig.database;
      const { rows } = await this.driver.query(
        'SELECT table_name AS name, table_type AS type, engine, table_rows, data_length, index_length, table_collation, table_comment FROM information_schema.tables WHERE table_schema = ? ORDER BY table_name',
        [db],
      );
      return rows.filter((r) => String(r.type ?? '').toLowerCase() === 'base table');
    }
    const { rows } = await this.driver.query(
      "SELECT name, type FROM sqlite_master WHERE type IN ('table') AND name NOT LIKE 'sqlite_%' ORDER BY name",
      [],
    );
    return rows;
  }

  async listViews(database) {
    if (this.isMysql) {
      const db = database ?? this.driver.connConfig.database;
      const { rows } = await this.driver.query(
        'SELECT table_name AS name FROM information_schema.views WHERE table_schema = ? ORDER BY table_name',
        [db],
      );
      return rows.map((r) => r.name);
    }
    const { rows } = await this.driver.query("SELECT name FROM sqlite_master WHERE type = 'view' ORDER BY name", []);
    return rows.map((r) => r.name);
  }

  async getColumns(table, database) {
    if (this.isMysql) {
      const db = database ?? this.driver.connConfig.database;
      const { rows } = await this.driver.query(
        'SELECT column_name, data_type, column_type, is_nullable, column_default, character_maximum_length, numeric_precision, numeric_scale, extra, column_key, column_comment FROM information_schema.columns WHERE table_schema = ? AND table_name = ? ORDER BY ordinal_position',
        [db, table],
      );
      return rows.map((c) => ({
        name: c.column_name,
        data_type: c.data_type,
        full_type: c.column_type,
        nullable: String(c.is_nullable).toUpperCase() === 'YES',
        default: c.column_default === undefined || c.column_default === '' ? (c.column_default === null ? null : c.column_default) : c.column_default,
        max_length: c.character_maximum_length ?? null,
        precision: c.numeric_precision ?? null,
        scale: c.numeric_scale ?? null,
        extra: c.extra ?? null,
        key: c.column_key ?? null,
        auto_increment: String(c.extra ?? '').includes('auto_increment'),
        comment: c.column_comment ?? null,
      }));
    }
    const ident = quoteIdent(table, 'sqlite');
    const { rows } = await this.driver.query(`PRAGMA table_info(${ident.replace(/"/g, '')})`, []);
    return rows.map((c) => ({
      name: c.name,
      data_type: (c.type ?? '').toLowerCase().replace(/\(.*\)$/, '') || 'text',
      full_type: c.type ?? null,
      nullable: c.notnull === 0,
      default: c.dflt_value === undefined ? null : c.dflt_value,
      max_length: null,
      precision: null,
      scale: null,
      extra: null,
      key: c.pk ? 'PRI' : '',
      auto_increment: false,
      comment: null,
    }));
  }

  async getIndexes(table, database) {
    if (this.isMysql) {
      const db = database ?? this.driver.connConfig.database;
      const { rows } = await this.driver.query(
        'SELECT index_name, non_unique, seq_in_index, column_name, index_type FROM information_schema.statistics WHERE table_schema = ? AND table_name = ? ORDER BY index_name, seq_in_index',
        [db, table],
      );
      const indexes = {};
      for (const row of rows) {
        const name = row.index_name;
        indexes[name] = indexes[name] ?? { name, unique: row.non_unique === 0, columns: [], type: row.index_type };
        indexes[name].columns.push(row.column_name);
      }
      return Object.values(indexes);
    }
    const ident = quoteIdent(table, 'sqlite').replace(/"/g, '');
    const { rows } = await this.driver.query(`PRAGMA index_list(${ident})`, []);
    const indexes = [];
    for (const row of rows) {
      const cols = await this.driver.query(`PRAGMA index_info(${String(row.name).replace(/'/g, "''")})`, []);
      indexes.push({
        name: row.name,
        unique: row.unique === 1,
        columns: cols.rows.map((c) => c.name),
        type: row.origin === 'pk' ? 'PRIMARY' : row.origin === 'u' ? 'UNIQUE' : 'INDEX',
      });
    }
    return indexes;
  }

  async getForeignKeys(table, database) {
    if (this.isMysql) {
      const db = database ?? this.driver.connConfig.database;
      const { rows } = await this.driver.query(
        `SELECT constraint_name, column_name, referenced_table_name, referenced_column_name,
                update_rule, delete_rule
         FROM information_schema.key_column_usage
         WHERE table_schema = ? AND table_name = ? AND referenced_table_name IS NOT NULL`,
        [db, table],
      );
      const fks = {};
      for (const row of rows) {
        fks[row.constraint_name] = fks[row.constraint_name] ?? {
          name: row.constraint_name,
          local_columns: [],
          referenced_table: row.referenced_table_name,
          referenced_columns: [],
          on_update: row.update_rule ?? null,
          on_delete: row.delete_rule ?? null,
        };
        fks[row.constraint_name].local_columns.push(row.column_name);
        fks[row.constraint_name].referenced_columns.push(row.referenced_column_name);
      }
      return Object.values(fks);
    }
    const ident = quoteIdent(table, 'sqlite').replace(/"/g, '');
    const { rows } = await this.driver.query(`PRAGMA foreign_key_list(${ident})`, []);
    const fks = {};
    for (const row of rows) {
      const id = String(row.id);
      fks[id] = fks[id] ?? {
        name: `fk_${id}`,
        local_columns: [],
        referenced_table: row.table,
        referenced_columns: [],
        on_update: row.on_update ?? null,
        on_delete: row.on_delete ?? null,
      };
      fks[id].local_columns.push(row.from);
      fks[id].referenced_columns.push(row.to);
    }
    return Object.values(fks);
  }

  async getConstraints(table, database) {
    if (this.isMysql) {
      const db = database ?? this.driver.connConfig.database;
      const { rows } = await this.driver.query(
        `SELECT constraint_name, constraint_type, enforced
         FROM information_schema.table_constraints
         WHERE table_schema = ? AND table_name = ?`,
        [db, table],
      );
      return rows.map((c) => ({ name: c.constraint_name, type: c.constraint_type, enforced: c.enforced ?? null }));
    }
    const indexes = await this.getIndexes(table, database);
    const fks = await this.getForeignKeys(table, database);
    const constraints = [];
    for (const index of indexes) {
      if (index.type === 'PRIMARY') constraints.push({ name: index.name, type: 'PRIMARY KEY', enforced: 'YES' });
      else if (index.unique) constraints.push({ name: index.name, type: 'UNIQUE', enforced: 'YES' });
    }
    for (const fk of fks) constraints.push({ name: fk.name, type: 'FOREIGN KEY', enforced: 'YES' });
    return constraints;
  }

  async getTableStatus(table, database) {
    if (this.isMysql) {
      const db = database ?? this.driver.connConfig.database;
      const { rows } = await this.driver.query(
        `SELECT engine, version, row_format, table_rows, avg_row_length, data_length,
                max_data_length, index_length, data_free, auto_increment, create_time,
                update_time, table_collation, table_comment
         FROM information_schema.tables WHERE table_schema = ? AND table_name = ?`,
        [db, table],
      );
      const row = rows[0] ?? null;
      if (!row) return null;
      return {
        engine: row.engine ?? null,
        version: row.version ?? null,
        row_format: row.row_format ?? null,
        rows: row.table_rows ?? null,
        avg_row_length: row.avg_row_length ?? null,
        data_length: row.data_length ?? null,
        index_length: row.index_length ?? null,
        data_free: row.data_free ?? null,
        auto_increment: row.auto_increment ?? null,
        create_time: row.create_time instanceof Date ? row.create_time.toISOString() : (row.create_time ?? null),
        update_time: row.update_time instanceof Date ? row.update_time.toISOString() : (row.update_time ?? null),
        collation: row.table_collation ?? null,
        comment: row.table_comment ?? null,
      };
    }
    const columns = await this.getColumns(table, database);
    const { rows } = await this.driver.query(`SELECT COUNT(*) AS n FROM ${quoteIdent(table, 'sqlite')}`, []);
    return {
      engine: 'SQLite',
      rows: rows[0]?.n ?? null,
      columns: columns.length,
      auto_increment: null,
      comment: null,
    };
  }

  async getRelationships(table, database) {
    const outgoing = await this.getForeignKeys(table, database);
    const incoming = [];
    if (this.isMysql) {
      const db = database ?? this.driver.connConfig.database;
      const { rows } = await this.driver.query(
        `SELECT table_name, constraint_name, column_name, referenced_column_name
         FROM information_schema.key_column_usage
         WHERE table_schema = ? AND referenced_table_name = ? AND referenced_table_name IS NOT NULL`,
        [db, table],
      );
      const byName = {};
      for (const row of rows) {
        byName[row.constraint_name] = byName[row.constraint_name] ?? {
          table: row.table_name,
          constraint: row.constraint_name,
          columns: [],
          referenced_columns: [],
        };
        byName[row.constraint_name].columns.push(row.column_name);
        byName[row.constraint_name].referenced_columns.push(row.referenced_column_name);
      }
      incoming.push(...Object.values(byName));
    } else {
      const { rows } = await this.driver.query(
        "SELECT name, sql FROM sqlite_master WHERE type = 'table' AND sql LIKE '%REFERENCES%'",
        [],
      );
      for (const row of rows) {
        const sqlText = String(row.sql ?? '');
        const escapedTable = table.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        const re = new RegExp('REFERENCES\\s+["\'`]?(?:\\w+["\'`]?\\.)?["\'`]?' + escapedTable + '["\'`]?\\s*\\(([^)]+)\\)', 'i');
        const match = re.exec(sqlText);
        if (match) {
          incoming.push({
            table: row.name,
            constraint: null,
            columns: match[1].split(',').map((c) => c.trim().replace(/["'`]/g, '')),
            referenced_columns: [],
          });
        }
      }
    }
    return { outgoing, incoming };
  }
}

export { clipRows };
