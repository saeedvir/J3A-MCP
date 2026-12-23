/**
 * Filesystem tools: 31 tools across read (14), write (11), delete (2) and
 * archive (4) groups. Delegates to FileReader/FileWriter/DirectoryManager/
 * FileManager/FileSearcher/ZipManager services.
 */
import { defineTool } from '../mcp/registry.js';
import { Schema, Input, PathFilter } from '../mcp/schema.js';
import { ToolException } from '../errors.js';

const A = { RO: { readOnlyHint: true }, RW: { destructiveHint: false, readOnlyHint: false, idempotentHint: false } };

function requiredStringList(args, key, maxItems) {
  if (!(key in args) || args[key] === null) throw new ToolException(`Missing required argument "${key}".`);
  if (!Array.isArray(args[key])) throw new ToolException(`Argument "${key}" must be an array of strings.`);
  if (args[key].length === 0) throw new ToolException(`Argument "${key}" must contain at least 1 item.`);
  if (args[key].length > maxItems) throw new ToolException(`Argument "${key}" accepts at most ${maxItems} items.`);
  return args[key].map((item) => Input.asString(item, `${key}[]`, 1, 4096));
}
const pathSchema = (desc) => Schema.string(desc, 1, 4096, { default: undefined });

function filters(guard, args) {
  return new PathFilter(guard, args.include ?? [], args.exclude ?? []);
}

function guardedCall(context, toolName, targetPath, fn) {
  const result = fn();
  context?.dispatcher?.recordMutation?.(toolName, targetPath, context);
  return result;
}

export function registerFilesystemTools({ registry, config, guard, reader, writer, scanner, dirs, files, searcher, zip }) {
  const read = ['read'];
  const write = ['write'];
  const del = ['delete'];
  const wa = ['write', 'archive'];
  const da = ['delete', 'archive'];

  const register = (tool) => registry.register(tool);

  /* ------------------------------- Read (14) ------------------------------- */

  register(defineTool({
    name: 'read_file',
    title: 'Read a text file',
    description: 'Read a UTF-8 text file (up to limits.max_read_bytes) and return content, line count, size, mtime and SHA-256. Binary files are refused. Use the returned sha256 as expected_sha256 in edit tools for safe concurrent edits.',
    inputSchema: Schema.object({
      path: Schema.string('Workspace-relative path of the text file.', 1, 4096),
    }, ['path']),
    requiredScopes: read,
    annotations: { readOnlyHint: true },
    execute(args) {
      Input.assertKnown(args, ['path']);
      return reader.readFile({ path: Input.requiredString(args, 'path', 4096, 1) });
    },
  }));

  register(defineTool({
    name: 'read_file_lines',
    title: 'Read a line range',
    description: 'Read a 1-based inclusive line range from a UTF-8 text file. The entire file must fit within limits.max_read_bytes.',
    inputSchema: Schema.object({
      path: Schema.string('Text file path.', 1, 4096),
      start_line: Schema.integer('First line (1-based, inclusive).', 1, null),
      end_line: Schema.integer('Last line (1-based, inclusive). Omit to read to the end.', 1, null),
    }, ['path', 'start_line']),
    requiredScopes: read,
    annotations: { readOnlyHint: true },
    execute(args) {
      Input.assertKnown(args, ['path', 'start_line', 'end_line']);
      return reader.readFileLines({
        path: Input.requiredString(args, 'path', 4096, 1),
        start_line: Input.requiredInt(args, 'start_line', 1, null),
        end_line: Input.nullableInt(args, 'end_line', 1, null),
      });
    },
  }));

  register(defineTool({
    name: 'read_file_chunk',
    title: 'Read a byte chunk',
    description: 'Read a byte range from a large UTF-8 text file without splitting multi-byte characters. next_offset is null at EOF.',
    inputSchema: Schema.object({
      path: Schema.string('Text file path.', 1, 4096),
      offset_bytes: Schema.integer('Byte offset to start reading from (UTF-8 character boundary).', 0, null),
      length_bytes: Schema.integer('Bytes to read, bounded by limits.max_chunk_bytes. Omit for up to 64 KiB.', 1, null),
    }, ['path', 'offset_bytes']),
    requiredScopes: read,
    annotations: { readOnlyHint: true },
    execute(args) {
      Input.assertKnown(args, ['path', 'offset_bytes', 'length_bytes']);
      return reader.readFileChunk({
        path: Input.requiredString(args, 'path', 4096, 1),
        offset_bytes: Input.requiredInt(args, 'offset_bytes', 0, null),
        length_bytes: Input.nullableInt(args, 'length_bytes', 1, null),
      });
    },
  }));

  register(defineTool({
    name: 'list_directory',
    title: 'List a directory',
    description: 'List direct children of a workspace-relative directory (non-recursive). Protected and excluded entries are omitted. Supports glob include/exclude filters and pagination.',
    inputSchema: Schema.object({
      path: Schema.string('Directory to list.', 1, 4096, { default: '.' }),
      page: Schema.integer('1-based page number.', 1, 100000, { default: 1 }),
      limit: Schema.integer('Items per page.', 1, null),
      include: Schema.stringList('Only include entries matching these glob patterns.', 200),
      exclude: Schema.stringList('Exclude entries matching these glob patterns.', 200),
    }),
    requiredScopes: read,
    annotations: { readOnlyHint: true },
    execute(args) {
      Input.assertKnown(args, ['path', 'page', 'limit', 'include', 'exclude']);
      const { page, limit } = Input.pagination(args, config);
      return dirs.listDirectory({
        path: Input.optionalString(args, 'path', '.', 4096),
        page, limit,
      }, filters(guard, args));
    },
  }));

  register(defineTool({
    name: 'list_directory_recursive',
    title: 'List a directory recursively',
    description: 'Recursively list files and directories under a path with depth, size, mtime and pagination. Symbolic links are never followed; excluded directories are skipped.',
    inputSchema: Schema.object({
      path: Schema.string('Root to scan.', 1, 4096, { default: '.' }),
      max_depth: Schema.integer('Maximum recursion depth.', 1, 64, { default: 3 }),
      page: Schema.integer('1-based page number.', 1, 100000, { default: 1 }),
      limit: Schema.integer('Items per page.', 1, null),
      include: Schema.stringList('Glob include patterns.', 200),
      exclude: Schema.stringList('Glob exclude patterns.', 200),
    }),
    requiredScopes: read,
    annotations: { readOnlyHint: true },
    execute(args) {
      Input.assertKnown(args, ['path', 'max_depth', 'page', 'limit', 'include', 'exclude']);
      const { page, limit } = Input.pagination(args, config);
      return dirs.listRecursive({
        path: Input.optionalString(args, 'path', '.', 4096),
        max_depth: Input.depth(args, 'max_depth', 3, config),
        page, limit,
      }, filters(guard, args));
    },
  }));

  register(defineTool({
    name: 'get_file_info',
    title: 'Get file metadata',
    description: 'Metadata for a file or directory: type, size, extension, MIME type, octal permissions, timestamps, binary flag, and (for reasonably sized files) SHA-256.',
    inputSchema: Schema.object({
      path: Schema.string('File or directory path.', 1, 4096),
      include_sha256: Schema.boolean('Include the SHA-256 digest for reasonably sized files.', true),
    }, ['path']),
    requiredScopes: read,
    annotations: { readOnlyHint: true },
    execute(args) {
      Input.assertKnown(args, ['path', 'include_sha256']);
      return files.fileInfo({
        path: Input.requiredString(args, 'path', 4096, 1),
        include_sha256: Input.optionalBool(args, 'include_sha256', true),
      });
    },
  }));

  register(defineTool({
    name: 'get_directory_tree',
    title: 'Get a directory tree',
    description: 'Nested tree of directories and files. Useful for understanding project structure. Truncates at the configured walk limit and skips excluded directories and symlinks.',
    inputSchema: Schema.object({
      path: Schema.string('Root directory.', 1, 4096, { default: '.' }),
      max_depth: Schema.integer('Maximum tree depth.', 1, 64, { default: 3 }),
      include: Schema.stringList('Glob include patterns; ancestors of matching nodes are retained.', 200),
      exclude: Schema.stringList('Glob exclude patterns.', 200),
    }),
    requiredScopes: read,
    annotations: { readOnlyHint: true },
    execute(args) {
      Input.assertKnown(args, ['path', 'max_depth', 'include', 'exclude']);
      return dirs.tree({
        path: Input.optionalString(args, 'path', '.', 4096),
        max_depth: Input.depth(args, 'max_depth', 3, config),
      }, filters(guard, args));
    },
  }));

  register(defineTool({
    name: 'get_directory_stats',
    title: 'Get directory statistics',
    description: 'Compute file count, directory count, total bytes, per-extension breakdown and empty directories for a path.',
    inputSchema: Schema.object({
      path: Schema.string('Directory.', 1, 4096, { default: '.' }),
      max_depth: Schema.integer('Depth for statistics.', 1, 64, { default: 10 }),
    }),
    requiredScopes: read,
    annotations: { readOnlyHint: true },
    execute(args) {
      Input.assertKnown(args, ['path', 'max_depth']);
      return dirs.stats({
        path: Input.optionalString(args, 'path', '.', 4096),
        max_depth: Input.depth(args, 'max_depth', 10, config),
      });
    },
  }));

  register(defineTool({
    name: 'find_files',
    title: 'Find files',
    description: 'Find files under a path by name glob, extension list and glob filters, with depth limit and pagination. Excluded directories and symbolic links are skipped.',
    inputSchema: Schema.object({
      path: Schema.string('Directory to search.', 1, 4096, { default: '.' }),
      name_pattern: Schema.nullableString('Optional glob matched against file names.', 255),
      extensions: Schema.stringList('Optional file extensions (with or without leading dot).', 100),
      max_depth: Schema.integer('Maximum recursion depth.', 1, 64, { default: 10 }),
      page: Schema.integer('1-based page number.', 1, 100000, { default: 1 }),
      limit: Schema.integer('Items per page.', 1, null),
      include: Schema.stringList('Glob include patterns.', 200),
      exclude: Schema.stringList('Glob exclude patterns.', 200),
    }),
    requiredScopes: read,
    annotations: { readOnlyHint: true },
    execute(args) {
      Input.assertKnown(args, ['path', 'name_pattern', 'extensions', 'max_depth', 'page', 'limit', 'include', 'exclude']);
      const { page, limit } = Input.pagination(args, config);
      return dirs.findFiles({
        path: Input.optionalString(args, 'path', '.', 4096),
        name_pattern: Input.nullableString(args, 'name_pattern', 255),
        extensions: Input.optionalStringArray(args, 'extensions', 100),
        max_depth: Input.depth(args, 'max_depth', 10, config),
        page, limit,
      }, filters(guard, args));
    },
  }));

  register(defineTool({
    name: 'find_empty_directories',
    title: 'Find empty directories',
    description: 'Find directories that contain no entries beneath a path, with pagination. Protected and excluded directories are ignored.',
    inputSchema: Schema.object({
      path: Schema.string('Directory to scan.', 1, 4096, { default: '.' }),
      max_depth: Schema.integer('Maximum recursion depth.', 1, 64, { default: 10 }),
      page: Schema.integer('1-based page number.', 1, 100000, { default: 1 }),
      limit: Schema.integer('Items per page.', 1, null),
      include: Schema.stringList('Glob include patterns.', 200),
      exclude: Schema.stringList('Glob exclude patterns.', 200),
    }),
    requiredScopes: read,
    annotations: { readOnlyHint: true },
    execute(args) {
      Input.assertKnown(args, ['path', 'max_depth', 'page', 'limit', 'include', 'exclude']);
      const { page, limit } = Input.pagination(args, config);
      return dirs.findEmptyDirectories({
        path: Input.optionalString(args, 'path', '.', 4096),
        max_depth: Input.depth(args, 'max_depth', 10, config),
        page, limit,
      }, filters(guard, args));
    },
  }));

  register(defineTool({
    name: 'search_text',
    title: 'Search text in files',
    description: 'Search workspace text files line-by-line for literal text. Skips binary files, oversized files, excluded directories, protected paths, and symlinks. Results are bounded and report truncation.',
    inputSchema: Schema.object({
      query: Schema.string('Literal text to find (single line; case-insensitive by default).', 1, 2000),
      paths: Schema.stringList('Files/directories to search.', 50, { default: ['.'] }),
      include: Schema.stringList('Glob include patterns.', 200),
      exclude: Schema.stringList('Glob exclude patterns.', 200),
      max_results: Schema.integer('Maximum matches to return.', 1, 5000),
      max_depth: Schema.integer('Maximum directory depth.', 1, 64, { default: 10 }),
      max_files: Schema.integer('Maximum files to scan.', 1, 1000000),
      case_sensitive: Schema.boolean('Case-sensitive matching.', false),
    }, ['query']),
    requiredScopes: read,
    annotations: { readOnlyHint: true },
    execute(args) {
      Input.assertKnown(args, ['query', 'paths', 'include', 'exclude', 'max_results', 'max_depth', 'max_files', 'case_sensitive']);
      return searcher.search({
        query: Input.requiredString(args, 'query', 2000, 1),
        paths: Input.optionalStringArray(args, 'paths', 50),
        max_results: Input.nullableInt(args, 'max_results', 1, 5000),
        max_depth: Input.depth(args, 'max_depth', 10, config),
        max_files: Input.nullableInt(args, 'max_files', 1, 1000000),
        case_sensitive: Input.optionalBool(args, 'case_sensitive', false),
        filters: filters(guard, args),
      }, { regex: false });
    },
  }));

  register(defineTool({
    name: 'search_regex',
    title: 'Search regex in files',
    description: 'Search workspace text files line-by-line with a regular expression (no delimiters). Same behavior and limits as search_text.',
    inputSchema: Schema.object({
      query: Schema.string('Regular expression (no delimiters).', 1, 4000),
      paths: Schema.stringList('Files/directories to search.', 50, { default: ['.'] }),
      include: Schema.stringList('Glob include patterns.', 200),
      exclude: Schema.stringList('Glob exclude patterns.', 200),
      max_results: Schema.integer('Maximum matches to return.', 1, 5000),
      max_depth: Schema.integer('Maximum directory depth.', 1, 64, { default: 10 }),
      max_files: Schema.integer('Maximum files to scan.', 1, 1000000),
    }, ['query']),
    requiredScopes: read,
    annotations: { readOnlyHint: true },
    execute(args) {
      Input.assertKnown(args, ['query', 'paths', 'include', 'exclude', 'max_results', 'max_depth', 'max_files']);
      return searcher.search({
        query: Input.requiredString(args, 'query', 4000, 1),
        paths: Input.optionalStringArray(args, 'paths', 50),
        max_results: Input.nullableInt(args, 'max_results', 1, 5000),
        max_depth: Input.depth(args, 'max_depth', 10, config),
        max_files: Input.nullableInt(args, 'max_files', 1, 1000000),
        case_sensitive: false,
        filters: filters(guard, args),
      }, { regex: true });
    },
  }));

  register(defineTool({
    name: 'zip_list',
    title: 'List ZIP entries',
    description: 'List entries of a ZIP archive with pagination: name, sizes, timestamps, directory/symlink/encryption flags, and safety checks. Does not extract anything.',
    inputSchema: Schema.object({
      archive: Schema.string('Workspace-relative path of the .zip archive.', 1, 4096),
      page: Schema.integer('1-based page number.', 1, 100000, { default: 1 }),
      limit: Schema.integer('Items per page.', 1, null),
    }, ['archive']),
    requiredScopes: read,
    annotations: { readOnlyHint: true },
    execute(args) {
      Input.assertKnown(args, ['archive', 'page', 'limit']);
      const { page, limit } = Input.pagination(args, config);
      return zip.list({ archive: Input.requiredString(args, 'archive', 4096, 1), page, limit });
    },
  }));

  register(defineTool({
    name: 'zip_inspect',
    title: 'Inspect a ZIP archive',
    description: 'Analyze a ZIP archive before extraction: entry counts, total sizes, compression ratio, largest files, encrypted entries, symlinks, unsafe path patterns, and whether it fits the configured extraction limits.',
    inputSchema: Schema.object({
      archive: Schema.string('ZIP path.', 1, 4096),
    }, ['archive']),
    requiredScopes: read,
    annotations: { readOnlyHint: true },
    execute(args) {
      Input.assertKnown(args, ['archive']);
      return zip.inspect({ archive: Input.requiredString(args, 'archive', 4096, 1) });
    },
  }));

  /* ------------------------------- Write (11) ------------------------------ */

  register(defineTool({
    name: 'create_file',
    title: 'Create a text file',
    description: 'Create a new UTF-8 text file in the workspace. Fails if the file already exists unless overwrite=true. Atomic.',
    inputSchema: Schema.object({
      path: Schema.string('Workspace-relative path.', 1, 4096),
      content: Schema.string('UTF-8 text content.', 0, null),
      overwrite: Schema.boolean('Replace an existing file.', false),
      create_dirs: Schema.boolean('Create missing parent directories.', true),
    }, ['path', 'content']),
    requiredScopes: write,
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false },
    execute(args, context) {
      Input.assertKnown(args, ['path', 'content', 'overwrite', 'create_dirs']);
      const result = writer.createFile({
        path: Input.requiredString(args, 'path', 4096, 1),
        content: Input.requiredString(args, 'content', 134217728, 0),
        overwrite: Input.optionalBool(args, 'overwrite', false),
        create_dirs: Input.optionalBool(args, 'create_dirs', true),
      });
      context?.dispatcher?.recordMutation?.('create_file', result.path, context);
      return result;
    },
  }));

  register(defineTool({
    name: 'write_file',
    title: 'Write a text file',
    description: 'Create or fully replace a UTF-8 text file atomically. Strongly recommended: pass expected_sha256 (from read_file/get_file_info) to avoid overwriting concurrent changes.',
    inputSchema: Schema.object({
      path: Schema.string('File path.', 1, 4096),
      content: Schema.string('Complete new content.', 0, null),
      expected_sha256: Schema.nullableString('Fail if the current file SHA-256 differs.', 64),
      expected_mtime_ms: Schema.integer('Fail if the current mtime (ms) differs.', 0, null),
      create_dirs: Schema.boolean('Create missing parents.', true),
    }, ['path', 'content']),
    requiredScopes: write,
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: true },
    execute(args, context) {
      Input.assertKnown(args, ['path', 'content', 'expected_sha256', 'expected_mtime_ms', 'create_dirs']);
      const result = writer.writeFile({
        path: Input.requiredString(args, 'path', 4096, 1),
        content: Input.requiredString(args, 'content', 134217728, 0),
        expected_sha256: Input.nullableString(args, 'expected_sha256', 64),
        expected_mtime_ms: Input.nullableInt(args, 'expected_mtime_ms', 0, null),
        create_dirs: Input.optionalBool(args, 'create_dirs', true),
      });
      context?.dispatcher?.recordMutation?.('write_file', result.path, context);
      return result;
    },
  }));

  register(defineTool({
    name: 'append_file',
    title: 'Append to a text file',
    description: 'Append UTF-8 text to a text file (or create it if missing), atomically. Refuses binary files and results that exceed limits.max_write_bytes.',
    inputSchema: Schema.object({
      path: Schema.string('Text file path.', 1, 4096),
      content: Schema.string('Text to append.', 0, null),
      expected_sha256: Schema.nullableString('Concurrency guard.', 64),
      create_if_missing: Schema.boolean('Create the file if it does not exist.', true),
    }, ['path', 'content']),
    requiredScopes: write,
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false },
    execute(args, context) {
      Input.assertKnown(args, ['path', 'content', 'expected_sha256', 'create_if_missing']);
      const result = writer.appendFile({
        path: Input.requiredString(args, 'path', 4096, 1),
        content: Input.requiredString(args, 'content', 134217728, 0),
        expected_sha256: Input.nullableString(args, 'expected_sha256', 64),
        create_if_missing: Input.optionalBool(args, 'create_if_missing', true),
      });
      context?.dispatcher?.recordMutation?.('append_file', result.path, context);
      return result;
    },
  }));

  register(defineTool({
    name: 'replace_in_file',
    title: 'Replace text in a file',
    description: 'Replace the first (or all, with replace_all=true) occurrences of literal text or a regular expression inside a UTF-8 text file. Fails if the search text is not found.',
    inputSchema: Schema.object({
      path: Schema.string('Text file.', 1, 4096),
      search: Schema.string('Literal text (or regex when use_regex=true).', 1, 4000),
      replace: Schema.string('Replacement (may be empty to delete; may contain $1 backreferences in regex mode).', 0, null),
      use_regex: Schema.boolean('Treat search as a regular expression.', false),
      replace_all: Schema.boolean('Replace every match.', false),
      expected_sha256: Schema.nullableString('Concurrency guard.', 64),
    }, ['path', 'search', 'replace']),
    requiredScopes: write,
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false },
    execute(args, context) {
      Input.assertKnown(args, ['path', 'search', 'replace', 'use_regex', 'replace_all', 'expected_sha256']);
      const result = writer.replaceInFile({
        path: Input.requiredString(args, 'path', 4096, 1),
        search: Input.requiredString(args, 'search', 4000, args.use_regex === true ? 1 : 0),
        replace: Input.requiredString(args, 'replace', 134217728, 0),
        use_regex: Input.optionalBool(args, 'use_regex', false),
        replace_all: Input.optionalBool(args, 'replace_all', false),
        expected_sha256: Input.nullableString(args, 'expected_sha256', 64),
      });
      context?.dispatcher?.recordMutation?.('replace_in_file', result.path, context);
      return result;
    },
  }));

  register(defineTool({
    name: 'replace_lines',
    title: 'Replace a line range',
    description: 'Replace an inclusive 1-based line range with new text, preserving the file\'s line-ending style.',
    inputSchema: Schema.object({
      path: Schema.string('Text file.', 1, 4096),
      start_line: Schema.integer('First line to replace (1-based, inclusive).', 1, null),
      end_line: Schema.integer('Last line to replace (1-based, inclusive).', 1, null),
      content: Schema.string('Replacement text (may be empty to delete the range).', 0, null),
      expected_sha256: Schema.nullableString('Concurrency guard.', 64),
      expected_mtime_ms: Schema.integer('Concurrency guard (mtime ms).', 0, null),
    }, ['path', 'start_line', 'end_line', 'content']),
    requiredScopes: write,
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false },
    execute(args, context) {
      Input.assertKnown(args, ['path', 'start_line', 'end_line', 'content', 'expected_sha256', 'expected_mtime_ms']);
      const result = writer.replaceLines({
        path: Input.requiredString(args, 'path', 4096, 1),
        start_line: Input.requiredInt(args, 'start_line', 1, null),
        end_line: Input.requiredInt(args, 'end_line', 1, null),
        content: Input.requiredString(args, 'content', 134217728, 0),
        expected_sha256: Input.nullableString(args, 'expected_sha256', 64),
        expected_mtime_ms: Input.nullableInt(args, 'expected_mtime_ms', 0, null),
      });
      context?.dispatcher?.recordMutation?.('replace_lines', result.path, context);
      return result;
    },
  }));

  register(defineTool({
    name: 'insert_content',
    title: 'Insert content before a line',
    description: 'Insert text before a given 1-based line number, preserving the file\'s line-ending style. Use line = total_lines + 1 to append at the end.',
    inputSchema: Schema.object({
      path: Schema.string('Text file.', 1, 4096),
      line: Schema.integer('Line before which to insert.', 1, null),
      content: Schema.string('Non-empty text to insert.', 1, null),
      expected_sha256: Schema.nullableString('Concurrency guard.', 64),
      expected_mtime_ms: Schema.integer('Concurrency guard (mtime ms).', 0, null),
    }, ['path', 'line', 'content']),
    requiredScopes: write,
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false },
    execute(args, context) {
      Input.assertKnown(args, ['path', 'line', 'content', 'expected_sha256', 'expected_mtime_ms']);
      const result = writer.insertContent({
        path: Input.requiredString(args, 'path', 4096, 1),
        line: Input.requiredInt(args, 'line', 1, null),
        content: Input.requiredString(args, 'content', 134217728, 1),
        expected_sha256: Input.nullableString(args, 'expected_sha256', 64),
        expected_mtime_ms: Input.nullableInt(args, 'expected_mtime_ms', 0, null),
      });
      context?.dispatcher?.recordMutation?.('insert_content', result.path, context);
      return result;
    },
  }));

  register(defineTool({
    name: 'create_directory',
    title: 'Create a directory',
    description: 'Create a directory. Reports already_existed=true if it was already present. Fails if a file exists at the path.',
    inputSchema: Schema.object({
      path: Schema.string('Directory path to create.', 1, 4096),
      recursive: Schema.boolean('Create missing parents.', true),
    }, ['path']),
    requiredScopes: write,
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: true },
    execute(args, context) {
      Input.assertKnown(args, ['path', 'recursive']);
      const result = dirs.createDirectory({
        path: Input.requiredString(args, 'path', 4096, 1),
        recursive: Input.optionalBool(args, 'recursive', true),
      });
      context?.dispatcher?.recordMutation?.('create_directory', result.path, context);
      return result;
    },
  }));

  register(defineTool({
    name: 'rename_path',
    title: 'Rename a path',
    description: 'Rename a file or directory to a new workspace-relative path. Fails if the destination exists unless overwrite=true. Refuses to replace non-empty directories.',
    inputSchema: Schema.object({
      path: Schema.string('Current path.', 1, 4096),
      new_path: Schema.string('New path.', 1, 4096),
      overwrite: Schema.boolean('Replace existing destination file or empty directory.', false),
      create_dirs: Schema.boolean('Create missing destination parents.', true),
    }, ['path', 'new_path']),
    requiredScopes: write,
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false },
    execute(args, context) {
      Input.assertKnown(args, ['path', 'new_path', 'overwrite', 'create_dirs']);
      const result = files.rename({
        path: Input.requiredString(args, 'path', 4096, 1),
        new_path: Input.requiredString(args, 'new_path', 4096, 1),
      }, {
        overwrite: Input.optionalBool(args, 'overwrite', false),
        createDirs: Input.optionalBool(args, 'create_dirs', true),
      });
      context?.dispatcher?.recordMutation?.('rename_path', `${result.source} -> ${result.destination}`, context);
      return result;
    },
  }));

  register(defineTool({
    name: 'move_path',
    title: 'Move a path',
    description: 'Move or rename a file or directory to a new workspace path. Protected/denied paths cannot be moved; symlinks are never followed when resolving parents.',
    inputSchema: Schema.object({
      source: Schema.string('Current path.', 1, 4096),
      destination: Schema.string('Destination path.', 1, 4096),
      overwrite: Schema.boolean('Replace existing destination file or empty directory.', false),
      create_dirs: Schema.boolean('Create missing destination parents.', true),
    }, ['source', 'destination']),
    requiredScopes: write,
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false },
    execute(args, context) {
      Input.assertKnown(args, ['source', 'destination', 'overwrite', 'create_dirs']);
      const result = files.move({
        source: Input.requiredString(args, 'source', 4096, 1),
        destination: Input.requiredString(args, 'destination', 4096, 1),
      }, {
        overwrite: Input.optionalBool(args, 'overwrite', false),
        createDirs: Input.optionalBool(args, 'create_dirs', true),
      });
      context?.dispatcher?.recordMutation?.('move_path', `${result.source} -> ${result.destination}`, context);
      return result;
    },
  }));

  register(defineTool({
    name: 'copy_path',
    title: 'Copy a path',
    description: 'Copy a file or directory tree within the workspace. Directory copies include files and subdirectories; protected/denied paths or symlinks inside the source abort the copy.',
    inputSchema: Schema.object({
      source: Schema.string('Source file or directory.', 1, 4096),
      destination: Schema.string('Destination path.', 1, 4096),
      overwrite: Schema.boolean('Replace existing destination file.', false),
      recursive: Schema.boolean('Required true to copy a directory and its contents.', true),
      create_dirs: Schema.boolean('Create missing destination parents.', true),
    }, ['source', 'destination']),
    requiredScopes: write,
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false },
    execute(args, context) {
      Input.assertKnown(args, ['source', 'destination', 'overwrite', 'recursive', 'create_dirs']);
      const result = files.copy({
        source: Input.requiredString(args, 'source', 4096, 1),
        destination: Input.requiredString(args, 'destination', 4096, 1),
      }, {
        overwrite: Input.optionalBool(args, 'overwrite', false),
        recursive: Input.optionalBool(args, 'recursive', true),
        createDirs: Input.optionalBool(args, 'create_dirs', true),
      });
      context?.dispatcher?.recordMutation?.('copy_path', `${result.source} -> ${result.destination}`, context);
      return result;
    },
  }));

  register(defineTool({
    name: 'set_permissions',
    title: 'Set file permissions',
    description: 'Change Unix-style permission bits (0000-7777, no special bits) on a workspace file or directory, optionally recursively. Symlinks and protected/denied paths are skipped.',
    inputSchema: Schema.object({
      path: Schema.string('File or directory.', 1, 4096),
      mode: Schema.string('Octal mode, e.g. "0644" or "755".', 3, 4),
      recursive: Schema.boolean('Apply to directory contents.', false),
    }, ['path', 'mode']),
    requiredScopes: write,
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: true },
    execute(args, context) {
      Input.assertKnown(args, ['path', 'mode', 'recursive']);
      const result = files.setPermissions({
        path: Input.requiredString(args, 'path', 4096, 1),
        mode: Input.requiredString(args, 'mode', 4, 3),
        recursive: Input.optionalBool(args, 'recursive', false),
      });
      context?.dispatcher?.recordMutation?.('set_permissions', result.path, context);
      return result;
    },
  }));

  /* ------------------------------- Delete (2) ------------------------------ */

  register(defineTool({
    name: 'delete_file',
    title: 'Delete a file',
    description: 'Permanently delete a single file or symbolic link inside the workspace. Directories are refused (use delete_directory). Irreversible.',
    inputSchema: Schema.object({
      path: Schema.string('File path.', 1, 4096),
    }, ['path']),
    requiredScopes: del,
    annotations: { readOnlyHint: false, destructiveHint: true, idempotentHint: true },
    execute(args, context) {
      Input.assertKnown(args, ['path']);
      const result = files.deleteFile({ path: Input.requiredString(args, 'path', 4096, 1) });
      context?.dispatcher?.recordMutation?.('delete_file', result.path, context);
      return result;
    },
  }));

  register(defineTool({
    name: 'delete_directory',
    title: 'Delete a directory',
    description: 'Permanently delete a directory. Empty directories can be deleted by default; non-empty directories require recursive=true and security.allow_recursive_delete=true. Aborts if the directory contains protected or denied paths.',
    inputSchema: Schema.object({
      path: Schema.string('Directory path.', 1, 4096),
      recursive: Schema.boolean('Delete non-empty directories.', false),
    }, ['path']),
    requiredScopes: del,
    annotations: { readOnlyHint: false, destructiveHint: true, idempotentHint: true },
    execute(args, context) {
      Input.assertKnown(args, ['path', 'recursive']);
      const result = dirs.deleteDirectory({
        path: Input.requiredString(args, 'path', 4096, 1),
        recursive: Input.optionalBool(args, 'recursive', false),
      }, config.get('security.allow_recursive_delete') === true);
      context?.dispatcher?.recordMutation?.('delete_directory', result.path, context);
      return result;
    },
  }));

  /* ------------------------------ Archive (4) ------------------------------ */

  register(defineTool({
    name: 'zip_create',
    title: 'Create a ZIP archive',
    description: 'Create a new ZIP archive from selected workspace files/directories. Archive path must end with .zip. Enforces archive.max_archive_entries and archive.max_archive_bytes. Symlinks, excluded and protected entries are skipped.',
    inputSchema: Schema.object({
      archive: Schema.string('Workspace-relative .zip path.', 1, 4096),
      sources: Schema.stringList('Workspace-relative files/directories to include.', 1000, { minItems: 1 }),
      compression_level: Schema.integer('ZIP compression level (0 = store, 9 = maximum).', 0, 9),
      overwrite: Schema.boolean('Replace an existing archive.', false),
    }, ['archive', 'sources']),
    requiredScopes: wa,
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false },
    execute(args, context) {
      Input.assertKnown(args, ['archive', 'sources', 'compression_level', 'overwrite']);
      const result = zip.create({
        archive: Input.requiredString(args, 'archive', 4096, 1),
        sources: requiredStringList(args, 'sources', 1000),
        compression_level: Input.nullableInt(args, 'compression_level', 0, 9),
        overwrite: Input.optionalBool(args, 'overwrite', false),
      });
      context?.dispatcher?.recordMutation?.('zip_create', result.archive, context);
      return result;
    },
  }));

  register(defineTool({
    name: 'zip_add',
    title: 'Add files to a ZIP archive',
    description: 'Add files/directories to an existing ZIP archive, optionally replacing entries with the same name when overwrite=true. Staged through a temporary copy and finalized atomically.',
    inputSchema: Schema.object({
      archive: Schema.string('Existing .zip archive.', 1, 4096),
      sources: Schema.stringList('Workspace-relative files/directories to add.', 1000, { minItems: 1 }),
      compression_level: Schema.integer('Compression level.', 0, 9),
      overwrite: Schema.boolean('Replace same-named entries.', false),
    }, ['archive', 'sources']),
    requiredScopes: wa,
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false },
    execute(args, context) {
      Input.assertKnown(args, ['archive', 'sources', 'compression_level', 'overwrite']);
      const result = zip.add({
        archive: Input.requiredString(args, 'archive', 4096, 1),
        sources: requiredStringList(args, 'sources', 1000),
        compression_level: Input.nullableInt(args, 'compression_level', 0, 9),
        overwrite: Input.optionalBool(args, 'overwrite', false),
      });
      context?.dispatcher?.recordMutation?.('zip_add', result.archive, context);
      return result;
    },
  }));

  register(defineTool({
    name: 'zip_extract',
    title: 'Extract a ZIP archive',
    description: 'Safely extract a ZIP archive into the workspace. Every entry is validated first (Zip Slip, symlinks, encryption, zip-bomb caps). Existing files are never overwritten unless overwrite=true; failures roll back created files.',
    inputSchema: Schema.object({
      archive: Schema.string('.zip archive to extract.', 1, 4096),
      destination: Schema.string('Workspace-relative destination directory.', 1, 4096, { default: '.' }),
      entries: Schema.stringList('Exact entry names or directory prefixes to extract (max 5000).', 5000),
      overwrite: Schema.boolean('Replace existing destination files.', false),
      create_dirs: Schema.boolean('Create the destination directory if missing.', true),
    }, ['archive']),
    requiredScopes: wa,
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false },
    execute(args, context) {
      Input.assertKnown(args, ['archive', 'destination', 'entries', 'overwrite', 'create_dirs']);
      const result = zip.extract({
        archive: Input.requiredString(args, 'archive', 4096, 1),
        destination: Input.optionalString(args, 'destination', '.', 4096),
        entries: Input.optionalStringArray(args, 'entries', 5000),
        overwrite: Input.optionalBool(args, 'overwrite', false),
        create_dirs: Input.optionalBool(args, 'create_dirs', true),
      });
      context?.dispatcher?.recordMutation?.('zip_extract', `${result.archive} -> ${result.destination}`, context);
      return result;
    },
  }));

  register(defineTool({
    name: 'delete_archive',
    title: 'Delete a ZIP archive',
    description: 'Permanently delete a .zip archive file from the workspace. Requires both delete and archive scopes. Irreversible.',
    inputSchema: Schema.object({
      archive: Schema.string('.zip archive path.', 1, 4096),
    }, ['archive']),
    requiredScopes: da,
    annotations: { readOnlyHint: false, destructiveHint: true, idempotentHint: true },
    execute(args, context) {
      Input.assertKnown(args, ['archive']);
      const result = zip.deleteArchive({ archive: Input.requiredString(args, 'archive', 4096, 1) });
      context?.dispatcher?.recordMutation?.('delete_archive', result.archive, context);
      return result;
    },
  }));
}
