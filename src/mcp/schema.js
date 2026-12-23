/**
 * JSON-schema builders and strict runtime argument validation for tools.
 * Violations become tool execution errors (isError: true) so the model can
 * correct its arguments and retry.
 */
import { ToolException, ValidationException, LimitException } from '../errors.js';

export const Schema = {
  object(properties, required = []) {
    const schema = {
      type: 'object',
      properties: properties === undefined || properties === null ? {} : properties,
      additionalProperties: false,
    };
    if (required.length > 0) schema.required = [...required];
    return schema;
  },
  string(description, minLength = null, maxLength = null, options = {}) {
    const schema = { type: 'string', description };
    if (minLength !== null) schema.minLength = minLength;
    if (maxLength !== null) schema.maxLength = maxLength;
    if (options.enum) schema.enum = options.enum;
    if (options.default !== undefined) schema.default = options.default;
    return schema;
  },
  integer(description, minimum = null, maximum = null, options = {}) {
    const schema = { type: 'integer', description };
    if (minimum !== null) schema.minimum = minimum;
    if (maximum !== null) schema.maximum = maximum;
    if (options.default !== undefined) schema.default = options.default;
    return schema;
  },
  boolean(description, defaultValue) {
    return { type: 'boolean', description, default: defaultValue };
  },
  stringList(description, maxItems = null, options = {}) {
    const schema = {
      type: 'array',
      description,
      items: { type: 'string', minLength: 1, maxLength: 4096 },
    };
    if (options.minItems) schema.minItems = options.minItems;
    if (maxItems !== null) schema.maxItems = maxItems;
    if (options.default !== undefined) schema.default = options.default;
    return schema;
  },
  nullableString(description, maxLength = null) {
    const schema = { type: ['string', 'null'], description };
    if (maxLength !== null) schema.maxLength = maxLength;
    return schema;
  },
};

export class Input {
  /** Reject unknown argument keys at runtime (tool-level error). */
  static assertKnown(args, allowed) {
    for (const key of Object.keys(args)) {
      if (!allowed.includes(key)) {
        throw new ToolException(`Unknown argument "${key}". Allowed arguments: ${allowed.join(', ')}.`);
      }
    }
  }

  static requiredString(args, key, max = 8192, min = 0) {
    if (!(key in args) || args[key] === null) throw new ToolException(`Missing required argument "${key}".`);
    return Input.asString(args[key], key, min, max);
  }

  static optionalString(args, key, defaultValue, max = 8192, min = 0) {
    if (!(key in args) || args[key] === null) return defaultValue;
    return Input.asString(args[key], key, min, max);
  }

  static nullableString(args, key, max = 8192, min = 0) {
    if (!(key in args) || args[key] === null) return null;
    return Input.asString(args[key], key, min, max);
  }

  static asString(value, key, min, max) {
    if (typeof value !== 'string') throw new ToolException(`Argument "${key}" must be a string.`);
    const len = Buffer.byteLength(value, 'utf8');
    if (min !== null && len < min) throw new ToolException(`Argument "${key}" must be at least ${min} bytes.`);
    if (max !== null && len > max) throw new ToolException(`Argument "${key}" must be at most ${max} bytes.`);
    return value;
  }

  static requiredInt(args, key, min = null, max = null) {
    if (!(key in args) || args[key] === null) throw new ToolException(`Missing required argument "${key}".`);
    return Input.asInt(args[key], key, min, max);
  }

  static optionalInt(args, key, defaultValue, min = null, max = null) {
    if (!(key in args) || args[key] === null) return defaultValue;
    return Input.asInt(args[key], key, min, max);
  }

  static nullableInt(args, key, min = null, max = null) {
    if (!(key in args) || args[key] === null) return null;
    return Input.asInt(args[key], key, min, max);
  }

  static asInt(value, key, min, max) {
    if (!Number.isInteger(value) || Object.is(value, -0)) {
      throw new ToolException(`Argument "${key}" must be an integer.`);
    }
    if (min !== null && value < min) throw new ToolException(`Argument "${key}" must be >= ${min}.`);
    if (max !== null && value > max) throw new ToolException(`Argument "${key}" must be <= ${max}.`);
    return value;
  }

  static optionalBool(args, key, defaultValue) {
    if (!(key in args) || args[key] === null) return defaultValue;
    if (typeof args[key] !== 'boolean') throw new ToolException(`Argument "${key}" must be a boolean.`);
    return args[key];
  }

  static optionalStringArray(args, key, maxItems = 200, defaultItems = null) {
    if (!(key in args) || args[key] === null) return defaultItems ?? [];
    if (!Array.isArray(args[key])) throw new ToolException(`Argument "${key}" must be an array of strings.`);
    if (args[key].length > maxItems) throw new ToolException(`Argument "${key}" accepts at most ${maxItems} items.`);
    return args[key].map((item) => Input.asString(item, `${key}[]`, 1, 4096));
  }

  static pagination(args, config) {
    const maxLimit = config.get('limits.pagination.max_limit');
    const page = Input.optionalInt(args, 'page', 1, 1, 100000);
    let limit = args.limit !== undefined && args.limit !== null
      ? Input.asInt(args.limit, 'limit', 1, maxLimit)
      : config.get('limits.pagination.default_limit');
    return { page, limit };
  }

  static depth(args, key, defaultDepth, config) {
    const maxDepth = Math.min(config.get('limits.max_tree_depth'), 64);
    return Input.optionalInt(args, key, defaultDepth, 1, maxDepth);
  }
}

/** Glob include/exclude filter matching against relative paths and basenames. */
export class PathFilter {
  constructor(guard, include = [], exclude = []) {
    this.includeRes = include.map((p) => guard.globToRegExp(p));
    this.excludeRes = exclude.map((p) => guard.globToRegExp(p));
  }

  match(relativePath, basename) {
    if (this.excludeRes.some((re) => re.test(relativePath) || re.test(basename))) return false;
    if (this.includeRes.length === 0) return true;
    return this.includeRes.some((re) => re.test(relativePath) || re.test(basename));
  }

  /** For tree building: keep ancestor directories above matching nodes. */
  keepAncestor(relativePath, isDir, depth) {
    if (this.includeRes.length === 0) return true;
    if (this.includeRes.some((re) => re.test(relativePath))) return true;
    return false;
  }
}
