/**
 * SQL classification (single statement + leading-keyword kind detection) and
 * parameterized SQL building with validated identifiers. Lexical pre-filter
 * layered with read-only statement checks — not a full SQL parser; the
 * configured database account's grants remain the final authority.
 */
import { DatabaseException, ValidationException } from '../errors.js';

const READ_KINDS = ['SELECT', 'SHOW', 'DESCRIBE', 'EXPLAIN'];

/** Strip single/double-quoted strings, backtick identifiers and comments. */
export function stripSqlLiterals(sql) {
  let out = '';
  let i = 0;
  let state = 'normal';
  while (i < sql.length) {
    const ch = sql[i];
    const next = sql[i + 1];
    if (state === 'normal') {
      if (ch === "'") { state = 'single'; i++; continue; }
      if (ch === '"') { state = 'double'; i++; continue; }
      if (ch === '`') { state = 'backtick'; i++; continue; }
      if (ch === '-' && next === '-') { state = 'line-comment'; i += 2; continue; }
      if (ch === '#') { state = 'line-comment'; i++; continue; }
      if (ch === '/' && next === '*') { state = 'block-comment'; i += 2; continue; }
      out += ch;
      i++;
      continue;
    }
    if (state === 'single') {
      if (ch === '\\' && next !== undefined) { i += 2; continue; }
      if (ch === "'") {
        if (next === "'") { i += 2; continue; }
        state = 'normal';
      }
      i++;
      continue;
    }
    if (state === 'double') {
      if (ch === '\\') { i += 2; continue; }
      if (ch === '"') {
        if (next === '"') { i += 2; continue; }
        state = 'normal';
      }
      i++;
      continue;
    }
    if (state === 'backtick') {
      if (ch === '`') {
        if (next === '`') { i += 2; continue; }
        state = 'normal';
      }
      i++;
      continue;
    }
    if (state === 'line-comment') {
      if (ch === '\n') state = 'normal';
      i++;
      continue;
    }
    if (state === 'block-comment') {
      if (ch === '*' && next === '/') { state = 'normal'; i += 2; continue; }
      i++;
      continue;
    }
  }
  return { stripped: out, closed: state === 'normal' };
}

export function splitStatements(sql) {
  const { stripped } = stripSqlLiterals(sql);
  const statements = [];
  let current = '';
  for (let i = 0; i < sql.length; i++) {
    current += sql[i];
    // stripped preserves positions: a ';' that survives stripping is a real separator.
    if (stripped[i] === ';') {
      const text = current.trim().replace(/;+$/, '').trim();
      if (text !== '') statements.push(text);
      current = '';
    }
  }
  const tail = current.trim().replace(/;+$/, '').trim();
  if (tail !== '') statements.push(tail);
  return statements;
}

function leadingKeyword(stripped) {
  return (stripped.replace(/^\s*\(+\s*/, '').match(/^[a-zA-Z]+/) ?? [''])[0].toUpperCase();
}

function skipCtes(stripped) {
  // WITH name AS (...) ... main statement: find the main keyword.
  let depth = 0;
  let i = 0;
  const upper = stripped.toUpperCase();
  if (!upper.startsWith('WITH')) return stripped;
  let mainStart = -1;
  let parenDepth = 0;
  while (i < stripped.length) {
    const ch = stripped[i];
    if (ch === '(') parenDepth++;
    else if (ch === ')') parenDepth--;
    else if (parenDepth === 0) {
      // after a closing CTE definition look for the next top-level keyword
      const rest = stripped.slice(i).toUpperCase();
      if (rest.startsWith('SELECT') || rest.startsWith('INSERT') || rest.startsWith('UPDATE')
        || rest.startsWith('DELETE') || rest.startsWith('REPLACE') || rest.startsWith('CREATE')) {
        mainStart = i;
        break;
      }
    }
    i++;
  }
  return mainStart >= 0 ? stripped.slice(mainStart) : stripped;
}

/** Classify a single SQL statement. Returns {kind, isRead}. */
export function classify(sql) {
  if (typeof sql !== 'string' || sql.trim() === '') {
    throw new ValidationException('SQL statement must be a non-empty string.');
  }
  const { stripped, closed } = stripSqlLiterals(sql);
  if (!closed) throw new ValidationException('SQL statement has unterminated quotes or comments.');
  const statements = splitStatements(sql);
  if (statements.length > 1) {
    throw new ValidationException('Exactly one SQL statement is required; multiple statements are not allowed.');
  }
  if (/\bINTO\s+(OUTFILE|DUMPFILE)\b/i.test(stripped)) {
    throw new ValidationException('SELECT ... INTO OUTFILE/DUMPFILE is not allowed.');
  }
  const main = skipCtes(stripped);
  let kind = leadingKeyword(main);
  if (kind === 'WITH') kind = 'SELECT'; // unparseable CTE fallback: main detection above
  if (kind === 'EXPLAIN') {
    const inner = main.replace(/^\s*EXPLAIN\s+(QUERY\s+PLAN\s+)?/i, '');
    const innerKind = leadingKeyword(inner);
    if (READ_KINDS.includes(innerKind) === false && innerKind !== '') {
      // EXPLAIN of DML is classified as that DML
      kind = innerKind;
    } else {
      kind = 'EXPLAIN';
    }
  }
  const isRead = READ_KINDS.includes(kind);
  return { kind, isRead, statements: statements.length };
}

/** Return whether a single UPDATE/DELETE statement has a real top-level WHERE. */
export function hasWhereClause(sql) {
  if (typeof sql !== 'string') return false;
  const { stripped, closed } = stripSqlLiterals(sql);
  if (!closed) return false;
  const main = skipCtes(stripped);
  const kind = leadingKeyword(main);
  if (kind !== 'UPDATE' && kind !== 'DELETE') return false;
  return /\bWHERE\b/i.test(main);
}

/** Capability required by a statement kind. */
export function capabilityForKind(kind) {
  switch (kind) {
    case 'INSERT':
    case 'UPDATE':
    case 'REPLACE':
      return 'db_write';
    case 'CREATE':
    case 'ALTER':
      return 'db_schema';
    case 'DELETE':
    case 'TRUNCATE':
      return 'db_delete';
    case 'DROP':
      return 'db_drop';
    default:
      return null;
  }
}

const DESTRUCTIVE_KINDS = ['DELETE', 'TRUNCATE', 'DROP', 'GRANT', 'CALL', 'SET', 'USE', 'LOCK', 'UNLOCK', 'START', 'BEGIN', 'COMMIT', 'ROLLBACK', 'SAVEPOINT', 'RENAME', 'RESET', 'FLUSH', 'KILL', 'LOAD', 'HANDLER', 'PURGE', 'SHUTDOWN', 'OPTIMIZE', 'REPAIR', 'ANALYZE', 'CACHE', 'CHECKSUM', 'CHECK', 'DO', 'EMPTY'];

export function isDestructiveKind(kind) {
  return DESTRUCTIVE_KINDS.includes(kind);
}

/* ------------------------------ SQL building ------------------------------ */

const IDENT_RE = /^[A-Za-z_][A-Za-z0-9_$]*(\.[A-Za-z_][A-Za-z0-9_$]*)?$/;
const IDENT_ANY_RE = /^[A-Za-z0-9_$]+$/;

export function quoteIdent(name, driver) {
  if (typeof name !== 'string' || name === '') throw new ValidationException('Identifier must be a non-empty string.');
  const parts = name.split('.');
  for (const part of parts) {
    if (!IDENT_ANY_RE.test(part) && !IDENT_RE.test(part)) {
      throw new ValidationException(`Invalid identifier: ${name.slice(0, 64)}`);
    }
  }
  const quote = driver === 'mysql' || driver === 'maria' ? '`' : '"';
  return parts.map((part) => (part === '*' ? '*' : quote + part + quote)).join('.');
}

export function validateColumnName(name, driver) {
  return quoteIdent(name, driver);
}

const WHERE_OPS = ['=', '<>', '!=', '<', '<=', '>', '>=', 'LIKE', 'NOT LIKE', 'IN', 'NOT IN', 'IS NULL', 'IS NOT NULL'];

export class SqlBuilder {
  constructor(driver) {
    this.driver = driver;
    this.params = [];
  }

  /** Build a WHERE clause from a filter object. */
  where(filters) {
    if (filters === undefined || filters === null) return { sql: '', params: [] };
    if (typeof filters !== 'object' || Array.isArray(filters)) {
      throw new ValidationException('where must be an object mapping columns to values.');
    }
    const keys = Object.keys(filters);
    if (keys.length === 0) return { sql: '', params: [] };
    const clauses = [];
    const params = [];
    for (const column of keys) {
      const ident = quoteIdent(column, this.driver);
      const condition = filters[column];
      if (condition === null || condition === undefined) {
        clauses.push(`${ident} IS NULL`);
        continue;
      }
      if (typeof condition === 'object' && !Array.isArray(condition) && 'operator' in condition) {
        const op = String(condition.operator).toUpperCase();
        if (!WHERE_OPS.includes(op)) {
          throw new ValidationException(`Unsupported where operator: ${condition.operator}`);
        }
        if (op === 'IS NULL') { clauses.push(`${ident} IS NULL`); continue; }
        if (op === 'IS NOT NULL') { clauses.push(`${ident} IS NOT NULL`); continue; }
        if (op === 'IN' || op === 'NOT IN') {
          const values = condition.value;
          if (!Array.isArray(values) || values.length === 0 || values.length > 200) {
            throw new ValidationException(`${op} requires an array of 1-200 scalar values.`);
          }
          for (const value of values) {
            if (value !== null && typeof value === 'object') throw new ValidationException(`${op} values must be scalars.`);
          }
          clauses.push(`${ident} ${op} (${values.map(() => '?').join(', ')})`);
          params.push(...values);
          continue;
        }
        const value = condition.value;
        if (value !== null && typeof value === 'object') throw new ValidationException(`Operator ${op} requires a scalar value.`);
        clauses.push(`${ident} ${op} ?`);
        params.push(value);
        continue;
      }
      if (typeof condition === 'object') {
        throw new ValidationException(`where condition for "${column}" must be a scalar or {operator, value} object.`);
      }
      clauses.push(`${ident} = ?`);
      params.push(condition);
    }
    return { sql: 'WHERE ' + clauses.join(' AND '), params };
  }

  orderBy(orderBy) {
    if (orderBy === undefined || orderBy === null) return '';
    if (!Array.isArray(orderBy) || orderBy.length === 0) return '';
    if (orderBy.length > 20) throw new ValidationException('order_by accepts at most 20 entries.');
    const parts = [];
    for (const entry of orderBy) {
      const text = String(entry).trim();
      const match = /^([A-Za-z_][A-Za-z0-9_$]*)(\s+(ASC|DESC))?$/i.exec(text.replace(/\./g, '_')) ?? /^([A-Za-z_][A-Za-z0-9_$]*(?:\.[A-Za-z_][A-Za-z0-9_$]*)?)(\s+(ASC|DESC))?$/i.exec(text);
      if (!match) throw new ValidationException(`Invalid order_by entry: ${text.slice(0, 64)}`);
      const ident = quoteIdent(match[1], this.driver);
      const direction = (match[2] ?? ' ASC').trim().toUpperCase();
      parts.push(`${ident} ${direction}`);
    }
    return 'ORDER BY ' + parts.join(', ');
  }

  columns(columns) {
    if (columns === undefined || columns === null || (Array.isArray(columns) && columns.length === 0)) return '*';
    if (!Array.isArray(columns)) throw new ValidationException('columns must be an array of column names.');
    if (columns.length === 1 && columns[0] === '*') return '*';
    if (columns.length > 200) throw new ValidationException('columns accepts at most 200 names.');
    return columns.map((name) => quoteIdent(String(name), this.driver)).join(', ');
  }

  /** Qualified table reference (schema-qualified on MySQL when database given). */
  table(table, database) {
    const ident = quoteIdent(table, this.driver);
    if (database && (this.driver === 'mysql' || this.driver === 'maria')) {
      return `${quoteIdent(database, this.driver)}.${ident}`;
    }
    return ident;
  }
}

/** Escape a LIKE term with `!` as the escape character. */
export function likeEscaped(term) {
  return term.replace(/!/g, '!!').replace(/%/g, '!%').replace(/_/g, '!_');
}

/** Validate a column definition object for DDL. */
export function validateColumnDefinition(def, driver) {
  if (def === null || typeof def !== 'object' || Array.isArray(def)) {
    throw new ValidationException('Each column definition must be an object.');
  }
  const allowed = ['name', 'type', 'nullable', 'default', 'primary_key', 'auto_increment', 'unique'];
  for (const key of Object.keys(def)) {
    if (!allowed.includes(key)) throw new ValidationException(`Unknown column definition key "${key}".`);
  }
  if (typeof def.name !== 'string' || !/^[A-Za-z_][A-Za-z0-9_$]*$/.test(def.name)) {
    throw new ValidationException('Column name must match [A-Za-z_][A-Za-z0-9_$]*.');
  }
  if (typeof def.type !== 'string' || def.type === '') {
    throw new ValidationException('Column type must be a non-empty string.');
  }
  // Restrict to a conservative set of common types with optional size suffix.
  const base = def.type.trim().toLowerCase().replace(/\s*\(.*\)$/, '').trim();
  const allowedTypes = driver === 'sqlite'
    ? ['integer', 'int', 'text', 'blob', 'real', 'float', 'double', 'numeric', 'decimal', 'boolean', 'varchar', 'char', 'datetime', 'date', 'timestamp', 'bigint', 'smallint']
    : ['int', 'integer', 'tinyint', 'smallint', 'mediumint', 'bigint', 'decimal', 'numeric', 'float', 'double', 'bit', 'boolean', 'bool', 'date', 'datetime', 'timestamp', 'time', 'year', 'char', 'varchar', 'binary', 'varbinary', 'blob', 'text', 'tinytext', 'mediumtext', 'longtext', 'enum', 'json', 'uuid'];
  if (!allowedTypes.includes(base)) {
    throw new ValidationException(`Unsupported column type "${def.type.slice(0, 32)}".`);
  }
  return def;
}

/** Render a column definition to SQL (validated). */
export function renderColumnDefinition(def, driver) {
  const validated = validateColumnDefinition(def, driver);
  const ident = quoteIdent(validated.name, driver);
  let sql = `${ident} ${validated.type.trim()}`;
  if (validated.nullable === false) sql += ' NOT NULL';
  if (validated.nullable === true) sql += ' NULL';
  if ('default' in validated && validated.default !== undefined) {
    if (validated.default === null) sql += ' DEFAULT NULL';
    else if (typeof validated.default === 'number' || typeof validated.default === 'boolean') sql += ` DEFAULT ${Number(validated.default)}`;
    else if (typeof validated.default === 'string' && validated.default.toUpperCase() === 'CURRENT_TIMESTAMP') sql += ' DEFAULT CURRENT_TIMESTAMP';
    else if (typeof validated.default === 'string') sql += ` DEFAULT '${validated.default.replace(/'/g, "''")}'`;
  }
  if (validated.auto_increment === true) {
    sql += driver === 'sqlite' ? ' PRIMARY KEY AUTOINCREMENT' : ' AUTO_INCREMENT';
  } else if (validated.primary_key === true) {
    sql += ' PRIMARY KEY';
  }
  if (validated.unique === true) sql += ' UNIQUE';
  return sql;
}
