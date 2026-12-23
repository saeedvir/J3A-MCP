# Tool reference

Every tool available on this server: 67 tools with the full scope set (all permissions
enabled, database module on, `db_drop` granted). What a concrete deployment sees is the
intersection with that deployment's token scopes and permission switches (see
[security.md](security.md)). Names, arguments and scopes below are extracted from the live
tool registry; `tools/list` on the wire returns the same schemas with
`additionalProperties: false`.

Effective scopes = token scopes ∩ server-wide permissions ∩ module switches. A tool the
caller cannot use is hidden from `tools/list` and rejected as "unknown".

| Group | Count (all scopes) |
|---|---|
| Filesystem | 26 |
| Archive (ZIP) | 5 |
| Database | 30 |
| Server diagnostics | 6 |
| **Total** | **67** |


## Filesystem tools (26)

All paths are workspace-relative and confined by the path guard (see [architecture.md](architecture.md#workspace-isolation)).

#### append_file

**Append to a text file** — _requires: write_

Append UTF-8 text to a text file (or create it if missing), atomically. Refuses binary files and results that exceed limits.max_write_bytes.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `path` | string | yes | — | min 1, max 4096 | Text file path. |
| `content` | string | yes | — | min 0 | Text to append. |
| `expected_sha256` | string / null | — | — | max 64 | Concurrency guard. |
| `create_if_missing` | boolean | — | `true` | — | Create the file if it does not exist. |

#### copy_path

**Copy a path** — _requires: write_

Copy a file or directory tree within the workspace. Directory copies include files and subdirectories; protected/denied paths or symlinks inside the source abort the copy.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `source` | string | yes | — | min 1, max 4096 | Source file or directory. |
| `destination` | string | yes | — | min 1, max 4096 | Destination path. |
| `overwrite` | boolean | — | `false` | — | Replace existing destination file. |
| `recursive` | boolean | — | `true` | — | Required true to copy a directory and its contents. |
| `create_dirs` | boolean | — | `true` | — | Create missing destination parents. |

#### create_directory

**Create a directory** — _requires: write_

Create a directory. Reports already_existed=true if it was already present. Fails if a file exists at the path.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `path` | string | yes | — | min 1, max 4096 | Directory path to create. |
| `recursive` | boolean | — | `true` | — | Create missing parents. |

#### create_file

**Create a text file** — _requires: write_

Create a new UTF-8 text file in the workspace. Fails if the file already exists unless overwrite=true. Atomic.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `path` | string | yes | — | min 1, max 4096 | Workspace-relative path. |
| `content` | string | yes | — | min 0 | UTF-8 text content. |
| `overwrite` | boolean | — | `false` | — | Replace an existing file. |
| `create_dirs` | boolean | — | `true` | — | Create missing parent directories. |

#### delete_archive

**Delete a ZIP archive** — _requires: delete, archive · destructive_

Permanently delete a .zip archive file from the workspace. Requires both delete and archive scopes. Irreversible.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `archive` | string | yes | — | min 1, max 4096 | .zip archive path. |

#### delete_directory

**Delete a directory** — _requires: delete · destructive_

Permanently delete a directory. Empty directories can be deleted by default; non-empty directories require recursive=true and security.allow_recursive_delete=true. Aborts if the directory contains protected or denied paths.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `path` | string | yes | — | min 1, max 4096 | Directory path. |
| `recursive` | boolean | — | `false` | — | Delete non-empty directories. |

#### delete_file

**Delete a file** — _requires: delete · destructive_

Permanently delete a single file or symbolic link inside the workspace. Directories are refused (use delete_directory). Irreversible.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `path` | string | yes | — | min 1, max 4096 | File path. |

#### find_empty_directories

**Find empty directories** — _requires: read · read-only_

Find directories that contain no entries beneath a path, with pagination. Protected and excluded directories are ignored.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `path` | string | — | `.` | min 1, max 4096 | Directory to scan. |
| `max_depth` | integer | — | `10` | ≥ 1, ≤ 64 | Maximum recursion depth. |
| `page` | integer | — | `1` | ≥ 1, ≤ 100000 | 1-based page number. |
| `limit` | integer | — | — | ≥ 1 | Items per page. |
| `include` | array | — | — | max 200 items | Glob include patterns. |
| `exclude` | array | — | — | max 200 items | Glob exclude patterns. |

#### find_files

**Find files** — _requires: read · read-only_

Find files under a path by name glob, extension list and glob filters, with depth limit and pagination. Excluded directories and symbolic links are skipped.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `path` | string | — | `.` | min 1, max 4096 | Directory to search. |
| `name_pattern` | string / null | — | — | max 255 | Optional glob matched against file names. |
| `extensions` | array | — | — | max 100 items | Optional file extensions (with or without leading dot). |
| `max_depth` | integer | — | `10` | ≥ 1, ≤ 64 | Maximum recursion depth. |
| `page` | integer | — | `1` | ≥ 1, ≤ 100000 | 1-based page number. |
| `limit` | integer | — | — | ≥ 1 | Items per page. |
| `include` | array | — | — | max 200 items | Glob include patterns. |
| `exclude` | array | — | — | max 200 items | Glob exclude patterns. |

#### get_directory_stats

**Get directory statistics** — _requires: read · read-only_

Compute file count, directory count, total bytes, per-extension breakdown and empty directories for a path.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `path` | string | — | `.` | min 1, max 4096 | Directory. |
| `max_depth` | integer | — | `10` | ≥ 1, ≤ 64 | Depth for statistics. |

#### get_directory_tree

**Get a directory tree** — _requires: read · read-only_

Nested tree of directories and files. Useful for understanding project structure. Truncates at the configured walk limit and skips excluded directories and symlinks.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `path` | string | — | `.` | min 1, max 4096 | Root directory. |
| `max_depth` | integer | — | `3` | ≥ 1, ≤ 64 | Maximum tree depth. |
| `include` | array | — | — | max 200 items | Glob include patterns; ancestors of matching nodes are retained. |
| `exclude` | array | — | — | max 200 items | Glob exclude patterns. |

#### get_file_info

**Get file metadata** — _requires: read · read-only_

Metadata for a file or directory: type, size, extension, MIME type, octal permissions, timestamps, binary flag, and (for reasonably sized files) SHA-256.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `path` | string | yes | — | min 1, max 4096 | File or directory path. |
| `include_sha256` | boolean | — | `true` | — | Include the SHA-256 digest for reasonably sized files. |

#### insert_content

**Insert content before a line** — _requires: write_

Insert text before a given 1-based line number, preserving the file's line-ending style. Use line = total_lines + 1 to append at the end.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `path` | string | yes | — | min 1, max 4096 | Text file. |
| `line` | integer | yes | — | ≥ 1 | Line before which to insert. |
| `content` | string | yes | — | min 1 | Non-empty text to insert. |
| `expected_sha256` | string / null | — | — | max 64 | Concurrency guard. |
| `expected_mtime_ms` | integer | — | — | ≥ 0 | Concurrency guard (mtime ms). |

#### list_directory

**List a directory** — _requires: read · read-only_

List direct children of a workspace-relative directory (non-recursive). Protected and excluded entries are omitted. Supports glob include/exclude filters and pagination.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `path` | string | — | `.` | min 1, max 4096 | Directory to list. |
| `page` | integer | — | `1` | ≥ 1, ≤ 100000 | 1-based page number. |
| `limit` | integer | — | — | ≥ 1 | Items per page. |
| `include` | array | — | — | max 200 items | Only include entries matching these glob patterns. |
| `exclude` | array | — | — | max 200 items | Exclude entries matching these glob patterns. |

#### list_directory_recursive

**List a directory recursively** — _requires: read · read-only_

Recursively list files and directories under a path with depth, size, mtime and pagination. Symbolic links are never followed; excluded directories are skipped.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `path` | string | — | `.` | min 1, max 4096 | Root to scan. |
| `max_depth` | integer | — | `3` | ≥ 1, ≤ 64 | Maximum recursion depth. |
| `page` | integer | — | `1` | ≥ 1, ≤ 100000 | 1-based page number. |
| `limit` | integer | — | — | ≥ 1 | Items per page. |
| `include` | array | — | — | max 200 items | Glob include patterns. |
| `exclude` | array | — | — | max 200 items | Glob exclude patterns. |

#### move_path

**Move a path** — _requires: write_

Move or rename a file or directory to a new workspace path. Protected/denied paths cannot be moved; symlinks are never followed when resolving parents.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `source` | string | yes | — | min 1, max 4096 | Current path. |
| `destination` | string | yes | — | min 1, max 4096 | Destination path. |
| `overwrite` | boolean | — | `false` | — | Replace existing destination file or empty directory. |
| `create_dirs` | boolean | — | `true` | — | Create missing destination parents. |

#### read_file

**Read a text file** — _requires: read · read-only_

Read a UTF-8 text file (up to limits.max_read_bytes) and return content, line count, size, mtime and SHA-256. Binary files are refused. Use the returned sha256 as expected_sha256 in edit tools for safe concurrent edits.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `path` | string | yes | — | min 1, max 4096 | Workspace-relative path of the text file. |

#### read_file_chunk

**Read a byte chunk** — _requires: read · read-only_

Read a byte range from a large UTF-8 text file without splitting multi-byte characters. next_offset is null at EOF.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `path` | string | yes | — | min 1, max 4096 | Text file path. |
| `offset_bytes` | integer | yes | — | ≥ 0 | Byte offset to start reading from (UTF-8 character boundary). |
| `length_bytes` | integer | — | — | ≥ 1 | Bytes to read, bounded by limits.max_chunk_bytes. Omit for up to 64 KiB. |

#### read_file_lines

**Read a line range** — _requires: read · read-only_

Read a 1-based inclusive line range from a UTF-8 text file. The entire file must fit within limits.max_read_bytes.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `path` | string | yes | — | min 1, max 4096 | Text file path. |
| `start_line` | integer | yes | — | ≥ 1 | First line (1-based, inclusive). |
| `end_line` | integer | — | — | ≥ 1 | Last line (1-based, inclusive). Omit to read to the end. |

#### rename_path

**Rename a path** — _requires: write_

Rename a file or directory to a new workspace-relative path. Fails if the destination exists unless overwrite=true. Refuses to replace non-empty directories.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `path` | string | yes | — | min 1, max 4096 | Current path. |
| `new_path` | string | yes | — | min 1, max 4096 | New path. |
| `overwrite` | boolean | — | `false` | — | Replace existing destination file or empty directory. |
| `create_dirs` | boolean | — | `true` | — | Create missing destination parents. |

#### replace_in_file

**Replace text in a file** — _requires: write_

Replace the first (or all, with replace_all=true) occurrences of literal text or a regular expression inside a UTF-8 text file. Fails if the search text is not found.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `path` | string | yes | — | min 1, max 4096 | Text file. |
| `search` | string | yes | — | min 1, max 4000 | Literal text (or regex when use_regex=true). |
| `replace` | string | yes | — | min 0 | Replacement (may be empty to delete; may contain $1 backreferences in regex mode). |
| `use_regex` | boolean | — | `false` | — | Treat search as a regular expression. |
| `replace_all` | boolean | — | `false` | — | Replace every match. |
| `expected_sha256` | string / null | — | — | max 64 | Concurrency guard. |

#### replace_lines

**Replace a line range** — _requires: write_

Replace an inclusive 1-based line range with new text, preserving the file's line-ending style.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `path` | string | yes | — | min 1, max 4096 | Text file. |
| `start_line` | integer | yes | — | ≥ 1 | First line to replace (1-based, inclusive). |
| `end_line` | integer | yes | — | ≥ 1 | Last line to replace (1-based, inclusive). |
| `content` | string | yes | — | min 0 | Replacement text (may be empty to delete the range). |
| `expected_sha256` | string / null | — | — | max 64 | Concurrency guard. |
| `expected_mtime_ms` | integer | — | — | ≥ 0 | Concurrency guard (mtime ms). |

#### search_regex

**Search regex in files** — _requires: read · read-only_

Search workspace text files line-by-line with a regular expression (no delimiters). Same behavior and limits as search_text.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `query` | string | yes | — | min 1, max 4000 | Regular expression (no delimiters). |
| `paths` | array | — | `.` | max 50 items | Files/directories to search. |
| `include` | array | — | — | max 200 items | Glob include patterns. |
| `exclude` | array | — | — | max 200 items | Glob exclude patterns. |
| `max_results` | integer | — | — | ≥ 1, ≤ 5000 | Maximum matches to return. |
| `max_depth` | integer | — | `10` | ≥ 1, ≤ 64 | Maximum directory depth. |
| `max_files` | integer | — | — | ≥ 1, ≤ 1000000 | Maximum files to scan. |

#### search_text

**Search text in files** — _requires: read · read-only_

Search workspace text files line-by-line for literal text. Skips binary files, oversized files, excluded directories, protected paths, and symlinks. Results are bounded and report truncation.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `query` | string | yes | — | min 1, max 2000 | Literal text to find (single line; case-insensitive by default). |
| `paths` | array | — | `.` | max 50 items | Files/directories to search. |
| `include` | array | — | — | max 200 items | Glob include patterns. |
| `exclude` | array | — | — | max 200 items | Glob exclude patterns. |
| `max_results` | integer | — | — | ≥ 1, ≤ 5000 | Maximum matches to return. |
| `max_depth` | integer | — | `10` | ≥ 1, ≤ 64 | Maximum directory depth. |
| `max_files` | integer | — | — | ≥ 1, ≤ 1000000 | Maximum files to scan. |
| `case_sensitive` | boolean | — | `false` | — | Case-sensitive matching. |

#### set_permissions

**Set file permissions** — _requires: write_

Change Unix-style permission bits (0000-7777, no special bits) on a workspace file or directory, optionally recursively. Symlinks and protected/denied paths are skipped.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `path` | string | yes | — | min 1, max 4096 | File or directory. |
| `mode` | string | yes | — | min 3, max 4 | Octal mode, e.g. "0644" or "755". |
| `recursive` | boolean | — | `false` | — | Apply to directory contents. |

#### write_file

**Write a text file** — _requires: write_

Create or fully replace a UTF-8 text file atomically. Strongly recommended: pass expected_sha256 (from read_file/get_file_info) to avoid overwriting concurrent changes.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `path` | string | yes | — | min 1, max 4096 | File path. |
| `content` | string | yes | — | min 0 | Complete new content. |
| `expected_sha256` | string / null | — | — | max 64 | Fail if the current file SHA-256 differs. |
| `expected_mtime_ms` | integer | — | — | ≥ 0 | Fail if the current mtime (ms) differs. |
| `create_dirs` | boolean | — | `true` | — | Create missing parents. |


## Archive (ZIP) tools (5)

Created on `node:zlib` with Zip-Slip, symlink, encrypted-entry and compression-ratio
(zip-bomb) defenses. Limits come from the `archive` config section.

#### zip_add

**Add files to a ZIP archive** — _requires: write, archive_

Add files/directories to an existing ZIP archive, optionally replacing entries with the same name when overwrite=true. Staged through a temporary copy and finalized atomically.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `archive` | string | yes | — | min 1, max 4096 | Existing .zip archive. |
| `sources` | array | yes | — | min 1 items, max 1000 items | Workspace-relative files/directories to add. |
| `compression_level` | integer | — | — | ≥ 0, ≤ 9 | Compression level. |
| `overwrite` | boolean | — | `false` | — | Replace same-named entries. |

#### zip_create

**Create a ZIP archive** — _requires: write, archive_

Create a new ZIP archive from selected workspace files/directories. Archive path must end with .zip. Enforces archive.max_archive_entries and archive.max_archive_bytes. Symlinks, excluded and protected entries are skipped.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `archive` | string | yes | — | min 1, max 4096 | Workspace-relative .zip path. |
| `sources` | array | yes | — | min 1 items, max 1000 items | Workspace-relative files/directories to include. |
| `compression_level` | integer | — | — | ≥ 0, ≤ 9 | ZIP compression level (0 = store, 9 = maximum). |
| `overwrite` | boolean | — | `false` | — | Replace an existing archive. |

#### zip_extract

**Extract a ZIP archive** — _requires: write, archive_

Safely extract a ZIP archive into the workspace. Every entry is validated first (Zip Slip, symlinks, encryption, zip-bomb caps). Existing files are never overwritten unless overwrite=true; failures roll back created files.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `archive` | string | yes | — | min 1, max 4096 | .zip archive to extract. |
| `destination` | string | — | `.` | min 1, max 4096 | Workspace-relative destination directory. |
| `entries` | array | — | — | max 5000 items | Exact entry names or directory prefixes to extract (max 5000). |
| `overwrite` | boolean | — | `false` | — | Replace existing destination files. |
| `create_dirs` | boolean | — | `true` | — | Create the destination directory if missing. |

#### zip_inspect

**Inspect a ZIP archive** — _requires: read · read-only_

Analyze a ZIP archive before extraction: entry counts, total sizes, compression ratio, largest files, encrypted entries, symlinks, unsafe path patterns, and whether it fits the configured extraction limits.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `archive` | string | yes | — | min 1, max 4096 | ZIP path. |

#### zip_list

**List ZIP entries** — _requires: read · read-only_

List entries of a ZIP archive with pagination: name, sizes, timestamps, directory/symlink/encryption flags, and safety checks. Does not extract anything.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `archive` | string | yes | — | min 1, max 4096 | Workspace-relative path of the .zip archive. |
| `page` | integer | — | `1` | ≥ 1, ≤ 100000 | 1-based page number. |
| `limit` | integer | — | — | ≥ 1 | Items per page. |


## Database tools (30)

Registered only when the database module is enabled. Named allowlisted connections only;
writes are capability-checked; destructive operations go through the two-phase confirmation
workflow (see [security.md](security.md#two-phase-confirmation)).

#### db_alter_table

**Alter a table** — _requires: db_schema_

Add columns or rename a table (executes directly); dropping columns is destructive and returns a confirmation preview.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `connection` | string / null | — | — | max 64 | Connection name. |
| `database` | string / null | — | — | max 255 | Optional schema selector (MySQL). |
| `table` | string | yes | — | min 1, max 255 | Table name. |
| `add_columns` | array | — | — | max 50 items | Column definitions to add (JSON strings), max 50. |
| `drop_columns` | array | — | — | max 50 items | Column names to drop (destructive, requires confirmation). |
| `rename_table` | string / null | — | — | max 255 | New table name. |

#### db_cancel_operation

**Cancel a pending database operation** — _requires: db_read_

Cancel a prepared destructive operation (owner token only). Returns cancelled true/false.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `operation_id` | string | yes | — | min 32, max 32 | Operation id (32 hex). |

#### db_confirm_operation

**Confirm a destructive database operation** — _requires: db_read · destructive_

Confirm and execute a prepared destructive operation after explicit user approval. Requires operation_id and challenge from the preparation tool. Single-use, time-limited and token-bound.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `operation_id` | string | yes | — | min 32, max 32 | Operation id from the preparation preview (32 hex). |
| `challenge` | string | yes | — | min 32, max 96 | Challenge from the preparation preview (32-96 chars). |

#### db_count_records

**Count records in a table** — _requires: db_read · read-only_

COUNT(*) of a table with structured where filters.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `connection` | string / null | — | — | max 64 | Connection name. |
| `database` | string / null | — | — | max 255 | Optional schema selector (MySQL). |
| `table` | string | yes | — | min 1, max 255 | Table name. |
| `where` | object | — | — | — |  |

#### db_create_table

**Create a table** — _requires: db_schema_

Create a table from validated column definitions. Plain creation executes directly; drop_if_exists=true prepares DROP TABLE IF EXISTS + CREATE TABLE and requires confirmation.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `connection` | string / null | — | — | max 64 | Connection name. |
| `database` | string / null | — | — | max 255 | Optional schema selector (MySQL). |
| `table` | string | yes | — | min 1, max 255 | Table name. |
| `columns` | array | yes | — | max 50 items | Column definitions (JSON strings), 1-50. |
| `if_not_exists` | boolean | — | `false` | — | Add IF NOT EXISTS. |
| `drop_if_exists` | boolean | — | `false` | — | Drop the table first (requires confirmation). |

#### db_delete_record

**Delete records (two-phase)** — _requires: db_delete · destructive_

Prepares a filtered DELETE and returns a confirmation preview; nothing is deleted until db_confirm_operation with the challenge.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `connection` | string / null | — | — | max 64 | Connection name. |
| `database` | string / null | — | — | max 255 | Optional schema selector (MySQL). |
| `table` | string | yes | — | min 1, max 255 | Table name. |
| `where` | object | yes | — | — |  |

#### db_describe_table

**Describe a table** — _requires: db_read · read-only_

Columns, indexes, constraints and status for a table.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `connection` | string / null | — | — | max 64 | Connection name. |
| `database` | string / null | — | — | max 255 | Optional schema selector (MySQL). |
| `table` | string | yes | — | min 1, max 255 | Table name. |

#### db_drop_table

**Drop a table (two-phase)** — _requires: db_drop · destructive_

Prepares DROP TABLE and returns a confirmation preview. The drop capability is off by default (permissions.database.drop / per-connection drop).

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `connection` | string / null | — | — | max 64 | Connection name. |
| `database` | string / null | — | — | max 255 | Optional schema selector (MySQL). |
| `table` | string | yes | — | min 1, max 255 | Table name. |
| `if_exists` | boolean | — | `false` | — | Add IF EXISTS. |

#### db_execute_query

**Execute a single SQL statement** — _requires: db_read_

Execute exactly one SQL statement. SELECT/SHOW/DESCRIBE/EXPLAIN run directly under db_read with row/byte caps. Write statements require the matching capability and, when configured, two-phase confirmation; destructive kinds always return a confirmation preview.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `connection` | string / null | — | — | max 64 | Connection name. |
| `sql` | string | yes | — | min 1, max 8000 | Single SQL statement (max 8000 bytes). |
| `params` | array | — | — | max 100 items | Bound parameter values (max 100). |
| `limit` | integer | — | — | ≥ 1 | Row cap for read statements. |
| `offset` | integer | — | — | ≥ 0 | Offset for read statements. |

#### db_explain_query

**Explain a SELECT query** — _requires: db_read · read-only_

EXPLAIN (MySQL) / EXPLAIN QUERY PLAN (SQLite) of a SELECT (including WITH ... SELECT); non-SELECT input is rejected.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `connection` | string / null | — | — | max 64 | Connection name. |
| `sql` | string | yes | — | min 1, max 8000 | Single SELECT statement (max 8000 bytes). |
| `params` | array | — | — | max 100 items | Bound parameter values (max 100). |

#### db_export_database

**Export a database/schema** — _requires: db_export_

Export every table (refuses when the database has more tables than max_tables, 1-50). Total size is checked cumulatively against database.max_export_size; an overflow removes all files written in that run.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `connection` | string / null | — | — | max 64 | Connection name. |
| `database` | string / null | — | — | max 255 | Optional schema selector (MySQL). |
| `format` | string | — | — | min 3, max 3, csv | sql | Export format: csv or sql (default csv). |
| `max_tables` | integer | — | `50` | ≥ 1, ≤ 50 | Maximum tables to export (1-50). |

#### db_export_table

**Export a table** — _requires: db_export_

Streamed CSV/SQL export of a table into database.export_directory. Returns the generated basename (never a full path), rows, columns and size. Exceeding database.max_export_size aborts and deletes the partial file.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `connection` | string / null | — | — | max 64 | Connection name. |
| `database` | string / null | — | — | max 255 | Optional schema selector (MySQL). |
| `table` | string | yes | — | min 1, max 255 | Table name. |
| `format` | string | — | — | min 3, max 3, csv | sql | Export format: csv (default) or sql. |
| `where` | object | — | — | — |  |
| `order_by` | array | — | — | max 20 items | Order entries (max 20). |
| `limit` | integer | — | — | ≥ 1 | Row limit. |

#### db_get_columns

**Get table columns** — _requires: db_read · read-only_

Column metadata for a table.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `connection` | string / null | — | — | max 64 | Connection name. |
| `database` | string / null | — | — | max 255 | Optional schema selector (MySQL). |
| `table` | string | yes | — | min 1, max 255 | Table name. |

#### db_get_constraints

**Get table constraints** — _requires: db_read · read-only_

Constraints of a table (primary key, unique, foreign keys).

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `connection` | string / null | — | — | max 64 | Connection name. |
| `database` | string / null | — | — | max 255 | Optional schema selector (MySQL). |
| `table` | string | yes | — | min 1, max 255 | Table name. |

#### db_get_export_status

**List database exports** — _requires: db_export · read-only_

List generated export files (basename, size, modified time) and the total count.

No arguments.

#### db_get_foreign_keys

**Get table foreign keys** — _requires: db_read · read-only_

Foreign keys of a table with local/referenced columns and rules.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `connection` | string / null | — | — | max 64 | Connection name. |
| `database` | string / null | — | — | max 255 | Optional schema selector (MySQL). |
| `table` | string | yes | — | min 1, max 255 | Table name. |

#### db_get_indexes

**Get table indexes** — _requires: db_read · read-only_

Index metadata for a table.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `connection` | string / null | — | — | max 64 | Connection name. |
| `database` | string / null | — | — | max 255 | Optional schema selector (MySQL). |
| `table` | string | yes | — | min 1, max 255 | Table name. |

#### db_get_records

**Get records from a table** — _requires: db_read · read-only_

Parameterized SELECT of a table with column selection, structured where filters, ordering and limit/offset (or page/limit pagination).

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `connection` | string / null | — | — | max 64 | Connection name. |
| `database` | string / null | — | — | max 255 | Optional schema selector (MySQL). |
| `table` | string | yes | — | min 1, max 255 | Table name. |
| `columns` | array | — | — | max 200 items | Selectable columns; "*" accepted only as the sole entry. |
| `where` | object | — | — | — |  |
| `order_by` | array | — | — | max 20 items | Order entries like "column" or "column DESC" (max 20). |
| `limit` | integer | — | — | ≥ 1 | Rows per page (bounded). |
| `offset` | integer | — | — | ≥ 0 | Offset. |
| `page` | integer | — | — | ≥ 1, ≤ 100000 | 1-based page (when offset omitted). |

#### db_get_server_info

**Database server information** — _requires: db_read · read-only_

Engine, server version, active database, charset, collation and server timezone for a configured connection.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `connection` | string / null | — | — | max 64 | Connection name. |
| `database` | string / null | — | — | max 255 | Optional schema selector (MySQL). |

#### db_get_table_relationships

**Get table relationships** — _requires: db_read · read-only_

Outgoing and incoming foreign-key relationships of a table.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `connection` | string / null | — | — | max 64 | Connection name. |
| `database` | string / null | — | — | max 255 | Optional schema selector (MySQL). |
| `table` | string | yes | — | min 1, max 255 | Table name. |

#### db_get_table_status

**Get table status** — _requires: db_read · read-only_

Engine, row counts, sizes and auto-increment status of a table.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `connection` | string / null | — | — | max 64 | Connection name. |
| `database` | string / null | — | — | max 255 | Optional schema selector (MySQL). |
| `table` | string | yes | — | min 1, max 255 | Table name. |

#### db_insert_record

**Insert a record** — _requires: db_write_

Insert one row into a table with bound values. Returns inserted and last_insert_id.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `connection` | string / null | — | — | max 64 | Connection name. |
| `database` | string / null | — | — | max 255 | Optional schema selector (MySQL). |
| `table` | string | yes | — | min 1, max 255 | Table name. |
| `values` | object | yes | — | — |  |

#### db_list_connections

**List database connections** — _requires: db_read · read-only_

List configured database connections (allowlist only): name, enabled, readonly, default. No hosts or credentials are returned.

No arguments.

#### db_list_databases

**List databases** — _requires: db_read · read-only_

List visible databases/schemas (system schemas hidden) for a configured connection.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `connection` | string / null | — | — | max 64 | Connection name. |
| `database` | string / null | — | — | max 255 | Optional schema selector (MySQL). |

#### db_list_tables

**List tables** — _requires: db_read · read-only_

Paginated list of tables in a schema/database of a configured connection.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `connection` | string / null | — | — | max 64 | Connection name. |
| `database` | string / null | — | — | max 255 | Optional schema selector (MySQL). |
| `page` | integer | — | `1` | ≥ 1, ≤ 100000 | 1-based page number. |
| `limit` | integer | — | — | ≥ 1 | Items per page. |

#### db_list_views

**List views** — _requires: db_read · read-only_

List views in a schema/database of a configured connection.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `connection` | string / null | — | — | max 64 | Connection name. |
| `database` | string / null | — | — | max 255 | Optional schema selector (MySQL). |

#### db_search_records

**Search records in a table** — _requires: db_read · read-only_

LIKE %term% search across the listed columns (or all columns when omitted), with !-escaped wildcards and an explicit ESCAPE clause.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `connection` | string / null | — | — | max 64 | Connection name. |
| `database` | string / null | — | — | max 255 | Optional schema selector (MySQL). |
| `table` | string | yes | — | min 1, max 255 | Table name. |
| `term` | string | yes | — | min 1, max 500 | Search term (1-500 bytes). |
| `columns` | array | — | — | max 200 items | Columns to search; omit to search all. |
| `limit` | integer | — | — | ≥ 1 | Rows per page (bounded). |
| `offset` | integer | — | — | ≥ 0 | Offset. |

#### db_test_connection

**Test a database connection** — _requires: db_read · read-only_

Open a configured connection and return engine/version/charset and duration. Failures are sanitized.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `connection` | string / null | — | — | max 64 | Configured connection name; omit for the default. |
| `database` | string / null | — | — | max 255 | Optional schema/database selector (MySQL). |

#### db_truncate_table

**Truncate a table (two-phase)** — _requires: db_delete · destructive_

Prepares truncation (TRUNCATE TABLE on MySQL, DELETE FROM on SQLite) and returns a confirmation preview; nothing happens until db_confirm_operation.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `connection` | string / null | — | — | max 64 | Connection name. |
| `database` | string / null | — | — | max 255 | Optional schema selector (MySQL). |
| `table` | string | yes | — | min 1, max 255 | Table name. |

#### db_update_record

**Update records** — _requires: db_write_

Update matching rows with bound values and a non-empty structured where filter. Returns updated count.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `connection` | string / null | — | — | max 64 | Connection name. |
| `database` | string / null | — | — | max 255 | Optional schema selector (MySQL). |
| `table` | string | yes | — | min 1, max 255 | Table name. |
| `values` | object | yes | — | — |  |
| `where` | object | yes | — | — |  |


## Server diagnostics tools (6)

Native Node.js runtime information. Read-only; individual tools are gated by
`permissions.server_info.*`.

#### server_check_capabilities

**Check server capabilities** — _requires: server_info · read-only_

Capability report: runtime version, operating system, web server, available core modules and function availability via reflection only. No shell or process execution.

No arguments.

#### server_get_database_info

**Configured database information** — _requires: server_info · read-only_

Curated metadata for configured database connections. When the database module is disabled every entry is status "skipped" with a note and no connection is attempted; when enabled, returns driver/engine/version/charset and sanitized errors — never credentials.

No arguments.

#### server_get_info

**Server information** — _requires: server_info · read-only_

OS family/name/release/architecture, Node.js version/runtime, timezone, server time (UTC ISO-8601), execution environment and hostname gating. Read-only.

No arguments.

#### server_get_node_config

**Node.js runtime configuration** — _requires: server_info · read-only_

Selected runtime directives (memory limits, event loop, uv threads, exec path basics). include_env_file=true additionally returns the process environment with secret-looking variables redacted, only when permissions.server_info.env_file_read=true. No agent-supplied path is ever accepted.

| Argument | Type | Required | Default | Constraints | Description |
|---|---|---|---|---|---|
| `directives` | array | — | — | max 100 items | Optional list of directive names to return (max 100); omit for the recommended set. |
| `include_env_file` | boolean | — | `false` | — | Return the redacted process environment. |

#### server_get_node_info

**Node.js runtime information** — _requires: server_info · read-only_

Node.js version/runtime details, loaded modules map, memory usage and capability report (worker threads, wasm, inspector). Read-only reflection only.

No arguments.

#### server_get_web_server_info

**Web server identification** — _requires: server_info · read-only_

Identify the front web server from server-provided environment only (SERVER_SOFTWARE / gateway variables); client headers are never used. Unknown setups report identification "unknown" with confidence "none".

No arguments.

