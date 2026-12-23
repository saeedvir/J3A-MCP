<?php

declare(strict_types=1);

namespace Assistant\Mcp\Tool;

use Assistant\Core\Config;
use Assistant\Filesystem\DirectoryManager;
use Assistant\Filesystem\FileManager;
use Assistant\Filesystem\FileWriter;

/**
 * Mutating filesystem tools: create/edit (write scope) and delete (delete scope).
 * Edits are atomic and support optimistic concurrency via expected_sha256 / expected_mtime_ms.
 */
final class EditTools
{
    private const MAX_CONTENT = 134_217_728; // 128 MiB; FileWriter enforces limits.max_write_bytes.

    public function __construct(
        private readonly FileWriter $writer,
        private readonly FileManager $files,
        private readonly DirectoryManager $directories,
        private readonly Config $config,
    ) {
    }

    public function register(ToolRegistry $registry): void
    {
        $this->registerCreateFile($registry);
        $this->registerWriteFile($registry);
        $this->registerAppendFile($registry);
        $this->registerReplaceInFile($registry);
        $this->registerReplaceLines($registry);
        $this->registerInsertContent($registry);
        $this->registerCreateDirectory($registry);
        $this->registerRenamePath($registry);
        $this->registerMovePath($registry);
        $this->registerCopyPath($registry);
        $this->registerSetPermissions($registry);
        $this->registerDeleteFile($registry);
        $this->registerDeleteDirectory($registry);
    }

    /** @return array<string, bool> */
    private static function mutating(bool $destructive = false, bool $idempotent = false): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => $destructive, 'idempotentHint' => $idempotent, 'openWorldHint' => false];
    }

    private function registerCreateFile(ToolRegistry $registry): void
    {
        $schema = Schema::object([
            'path' => Schema::string('Workspace-relative path of the file to create.', null, 4096),
            'content' => Schema::string('UTF-8 text content to write.', null, self::MAX_CONTENT),
            'overwrite' => Schema::boolean('Replace the file if it already exists (default false: fail with a conflict).', false),
            'create_dirs' => Schema::boolean('Create missing parent directories automatically.', true),
        ], ['path', 'content']);
        $registry->register(new ClosureTool(
            'create_file',
            'Create file',
            'Create a new UTF-8 text file in the workspace. By default fails if the file already exists; set overwrite=true to replace it. Writes are atomic (temp file + rename). Fails if content plus headers would exceed limits.max_write_bytes.',
            $schema,
            ['write'],
            function (array $a): array {
                Input::assertKnown($a, ['path', 'content', 'overwrite', 'create_dirs']);
                return $this->writer->create(
                    Input::requiredString($a, 'path', 4096, 1),
                    Input::requiredString($a, 'content', self::MAX_CONTENT, 0),
                    Input::optionalBool($a, 'overwrite', false),
                    Input::optionalBool($a, 'create_dirs', true)
                );
            },
            self::mutating(false, false)
        ));
    }

    private function registerWriteFile(ToolRegistry $registry): void
    {
        $schema = Schema::object([
            'path' => Schema::string('Workspace-relative path of the file to write.', null, 4096),
            'content' => Schema::string('Complete new UTF-8 text content of the file.', null, self::MAX_CONTENT),
            'expected_sha256' => Schema::nullableString('Optimistic concurrency guard: fail if the current file SHA-256 differs (use the value returned by read_file).', 64),
            'expected_mtime_ms' => Schema::integer('Optimistic concurrency guard: fail if the current mtime (milliseconds) differs.', 0),
            'create_dirs' => Schema::boolean('Create missing parent directories automatically.', true),
        ], ['path', 'content']);
        $registry->register(new ClosureTool(
            'write_file',
            'Write file',
            'Create or fully replace a UTF-8 text file atomically with the given content. Strongly recommended: pass expected_sha256 (from read_file/get_file_info) to avoid overwriting concurrent changes. Fails if the resulting file exceeds limits.max_write_bytes.',
            $schema,
            ['write'],
            function (array $a): array {
                Input::assertKnown($a, ['path', 'content', 'expected_sha256', 'expected_mtime_ms', 'create_dirs']);
                return $this->writer->write(
                    Input::requiredString($a, 'path', 4096, 1),
                    Input::requiredString($a, 'content', self::MAX_CONTENT, 0),
                    Input::nullableString($a, 'expected_sha256', 64, 64),
                    Input::nullableInt($a, 'expected_mtime_ms', 0),
                    Input::optionalBool($a, 'create_dirs', true)
                );
            },
            self::mutating(false, true)
        ));
    }

    private function registerAppendFile(ToolRegistry $registry): void
    {
        $schema = Schema::object([
            'path' => Schema::string('Workspace-relative path of the text file.', null, 4096),
            'content' => Schema::string('UTF-8 text to append.', null, self::MAX_CONTENT),
            'expected_sha256' => Schema::nullableString('Fail if the current file SHA-256 differs.', 64),
            'create_if_missing' => Schema::boolean('Create the file (and parent directories) if it does not exist.', true),
        ], ['path', 'content']);
        $registry->register(new ClosureTool(
            'append_file',
            'Append to file',
            'Append UTF-8 text to a text file (or create it if missing), writing atomically. Refuses binary files and files that would exceed limits.max_write_bytes.',
            $schema,
            ['write'],
            function (array $a): array {
                Input::assertKnown($a, ['path', 'content', 'expected_sha256', 'create_if_missing']);
                return $this->writer->append(
                    Input::requiredString($a, 'path', 4096, 1),
                    Input::requiredString($a, 'content', self::MAX_CONTENT, 0),
                    Input::nullableString($a, 'expected_sha256', 64, 64),
                    Input::optionalBool($a, 'create_if_missing', true)
                );
            },
            self::mutating(false, false)
        ));
    }

    private function registerReplaceInFile(ToolRegistry $registry): void
    {
        $schema = Schema::object([
            'path' => Schema::string('Workspace-relative path of the text file.', null, 4096),
            'search' => Schema::string('Literal text (or regular expression when use_regex=true) to find.', 1, 4000),
            'replace' => Schema::string('Replacement text. May be empty to remove the match. With use_regex=true this may contain $1 / \\1 backreferences.', null, self::MAX_CONTENT),
            'use_regex' => Schema::boolean('Treat search as a regular expression (no delimiters; evaluated line-by-line with PCRE backtrack limits).', false),
            'replace_all' => Schema::boolean('Replace every occurrence (literal) or all matches (regex). Default replaces only the first occurrence.', false),
            'expected_sha256' => Schema::nullableString('Fail if the current file SHA-256 differs.', 64),
        ], ['path', 'search', 'replace']);
        $registry->register(new ClosureTool(
            'replace_in_file',
            'Replace text in file',
            'Replace the first (or all, with replace_all=true) occurrences of literal text or a regular expression inside a UTF-8 text file. Fails if search is not found, so verify the text first. Supports expected_sha256 concurrency protection.',
            $schema,
            ['write'],
            function (array $a): array {
                Input::assertKnown($a, ['path', 'search', 'replace', 'use_regex', 'replace_all', 'expected_sha256']);
                return $this->writer->replaceInFile(
                    Input::requiredString($a, 'path', 4096, 1),
                    Input::requiredString($a, 'search', 4000, 1),
                    Input::requiredString($a, 'replace', self::MAX_CONTENT, 0),
                    Input::optionalBool($a, 'use_regex', false),
                    Input::optionalBool($a, 'replace_all', false),
                    Input::nullableString($a, 'expected_sha256', 64, 64)
                );
            },
            self::mutating(false, false)
        ));
    }

    private function registerReplaceLines(ToolRegistry $registry): void
    {
        $schema = Schema::object([
            'path' => Schema::string('Workspace-relative path of the text file.', null, 4096),
            'start_line' => Schema::integer('First line to replace (1-based, inclusive).', 1),
            'end_line' => Schema::integer('Last line to replace (1-based, inclusive).', 1),
            'content' => Schema::string('Replacement text for the selected line range (may be empty to delete the lines).', null, self::MAX_CONTENT),
            'expected_sha256' => Schema::nullableString('Fail if the current file SHA-256 differs.', 64),
            'expected_mtime_ms' => Schema::integer('Fail if the current mtime (milliseconds) differs.', 0),
        ], ['path', 'start_line', 'end_line', 'content']);
        $registry->register(new ClosureTool(
            'replace_lines',
            'Replace lines in file',
            'Replace an inclusive 1-based line range with new text, preserving the file\'s line-ending style. Fails if the range is outside the file. Supports expected_sha256 / expected_mtime_ms concurrency protection.',
            $schema,
            ['write'],
            function (array $a): array {
                Input::assertKnown($a, ['path', 'start_line', 'end_line', 'content', 'expected_sha256', 'expected_mtime_ms']);
                return $this->writer->replaceLines(
                    Input::requiredString($a, 'path', 4096, 1),
                    Input::requiredInt($a, 'start_line', 1),
                    Input::requiredInt($a, 'end_line', 1),
                    Input::requiredString($a, 'content', self::MAX_CONTENT, 0),
                    Input::nullableString($a, 'expected_sha256', 64, 64),
                    Input::nullableInt($a, 'expected_mtime_ms', 0)
                );
            },
            self::mutating(false, false)
        ));
    }

    private function registerInsertContent(ToolRegistry $registry): void
    {
        $schema = Schema::object([
            'path' => Schema::string('Workspace-relative path of the text file.', null, 4096),
            'line' => Schema::integer('Line number before which to insert (1-based). Use total_lines + 1 to append at the end.', 1),
            'content' => Schema::string('Non-empty UTF-8 text to insert.', null, self::MAX_CONTENT),
            'expected_sha256' => Schema::nullableString('Fail if the current file SHA-256 differs.', 64),
            'expected_mtime_ms' => Schema::integer('Fail if the current mtime (milliseconds) differs.', 0),
        ], ['path', 'line', 'content']);
        $registry->register(new ClosureTool(
            'insert_content',
            'Insert content at line',
            'Insert text before a given 1-based line number in a UTF-8 text file, preserving the file\'s line-ending style. Use line = total_lines + 1 to append at the end. Supports expected_sha256 / expected_mtime_ms.',
            $schema,
            ['write'],
            function (array $a): array {
                Input::assertKnown($a, ['path', 'line', 'content', 'expected_sha256', 'expected_mtime_ms']);
                return $this->writer->insertContent(
                    Input::requiredString($a, 'path', 4096, 1),
                    Input::requiredInt($a, 'line', 1),
                    Input::requiredString($a, 'content', self::MAX_CONTENT, 1),
                    Input::nullableString($a, 'expected_sha256', 64, 64),
                    Input::nullableInt($a, 'expected_mtime_ms', 0)
                );
            },
            self::mutating(false, false)
        ));
    }

    private function registerCreateDirectory(ToolRegistry $registry): void
    {
        $schema = Schema::object([
            'path' => Schema::string('Workspace-relative directory path to create.', null, 4096),
            'recursive' => Schema::boolean('Create missing parent directories.', true),
        ], ['path']);
        $registry->register(new ClosureTool(
            'create_directory',
            'Create directory',
            'Create a directory in the workspace. Reports already_existed=true when the directory is already present. Fails if a file exists at the path.',
            $schema,
            ['write'],
            function (array $a): array {
                Input::assertKnown($a, ['path', 'recursive']);
                return $this->directories->createDirectory(
                    Input::requiredString($a, 'path', 4096, 1),
                    Input::optionalBool($a, 'recursive', true)
                );
            },
            self::mutating(false, true)
        ));
    }

    private function registerRenamePath(ToolRegistry $registry): void
    {
        $schema = Schema::object([
            'path' => Schema::string('Current workspace-relative path (file or directory).', null, 4096),
            'new_path' => Schema::string('New workspace-relative path in the same or another directory.', null, 4096),
            'overwrite' => Schema::boolean('Allow replacing an existing destination file or empty directory.', false),
            'create_dirs' => Schema::boolean('Create missing destination parent directories.', true),
        ], ['path', 'new_path']);
        $registry->register(new ClosureTool(
            'rename_path',
            'Rename path',
            'Rename a file or directory to a new workspace-relative name (same as move_path). Fails if the destination exists unless overwrite=true. Refuses to replace non-empty directories.',
            $schema,
            ['write'],
            function (array $a): array {
                Input::assertKnown($a, ['path', 'new_path', 'overwrite', 'create_dirs']);
                return $this->files->rename(
                    Input::requiredString($a, 'path', 4096, 1),
                    Input::requiredString($a, 'new_path', 4096, 1),
                    Input::optionalBool($a, 'overwrite', false),
                    Input::optionalBool($a, 'create_dirs', true)
                );
            },
            self::mutating(true, false)
        ));
    }

    private function registerMovePath(ToolRegistry $registry): void
    {
        $schema = Schema::object([
            'source' => Schema::string('Current workspace-relative path of the file or directory to move.', null, 4096),
            'destination' => Schema::string('Destination workspace-relative path.', null, 4096),
            'overwrite' => Schema::boolean('Allow replacing an existing destination file or empty directory.', false),
            'create_dirs' => Schema::boolean('Create missing destination parent directories.', true),
        ], ['source', 'destination']);
        $registry->register(new ClosureTool(
            'move_path',
            'Move path',
            'Move or rename a workspace file or directory to a new path. Works across directories on the same filesystem. Protected/denied paths cannot be moved, and symbolic links are never followed when resolving parents.',
            $schema,
            ['write'],
            function (array $a): array {
                Input::assertKnown($a, ['source', 'destination', 'overwrite', 'create_dirs']);
                return $this->files->move(
                    Input::requiredString($a, 'source', 4096, 1),
                    Input::requiredString($a, 'destination', 4096, 1),
                    Input::optionalBool($a, 'overwrite', false),
                    Input::optionalBool($a, 'create_dirs', true)
                );
            },
            self::mutating(true, false)
        ));
    }

    private function registerCopyPath(ToolRegistry $registry): void
    {
        $schema = Schema::object([
            'source' => Schema::string('Workspace-relative source file or directory.', null, 4096),
            'destination' => Schema::string('Workspace-relative destination path.', null, 4096),
            'overwrite' => Schema::boolean('Allow replacing an existing destination file.', false),
            'recursive' => Schema::boolean('Required true to copy a directory and its contents.', true),
            'create_dirs' => Schema::boolean('Create missing destination parent directories.', true),
        ], ['source', 'destination']);
        $registry->register(new ClosureTool(
            'copy_path',
            'Copy path',
            'Copy a file or directory tree within the workspace. Directory copies include files and subdirectories but skip nothing silently: protected/denied paths or symbolic links inside the source abort the copy and clean up partial output.',
            $schema,
            ['write'],
            function (array $a): array {
                Input::assertKnown($a, ['source', 'destination', 'overwrite', 'recursive', 'create_dirs']);
                return $this->files->copy(
                    Input::requiredString($a, 'source', 4096, 1),
                    Input::requiredString($a, 'destination', 4096, 1),
                    Input::optionalBool($a, 'overwrite', false),
                    Input::optionalBool($a, 'recursive', true),
                    Input::optionalBool($a, 'create_dirs', true)
                );
            },
            self::mutating(false, false)
        ));
    }

    private function registerSetPermissions(ToolRegistry $registry): void
    {
        $schema = Schema::object([
            'path' => Schema::string('Workspace-relative file or directory.', null, 4096),
            'mode' => Schema::string('Octal permission mode with 3 or 4 digits, e.g. "0644" or "755". Special bits (setuid/setgid/sticky) are not allowed.', 3, 4),
            'recursive' => Schema::boolean('Apply to directory contents recursively.', false),
        ], ['path', 'mode']);
        $registry->register(new ClosureTool(
            'set_permissions',
            'Set permissions',
            'Change Unix-style permission bits (0000-0777) of a workspace file or directory, optionally recursively. Symbolic links and protected/denied paths are skipped. On Windows this may have no effect on access checks.',
            $schema,
            ['write'],
            function (array $a): array {
                Input::assertKnown($a, ['path', 'mode', 'recursive']);
                return $this->files->setPermissions(
                    Input::requiredString($a, 'path', 4096, 1),
                    Input::requiredString($a, 'mode', 4, 3),
                    Input::optionalBool($a, 'recursive', false)
                );
            },
            self::mutating(false, true)
        ));
    }

    private function registerDeleteFile(ToolRegistry $registry): void
    {
        $schema = Schema::object([
            'path' => Schema::string('Workspace-relative path of the file (or symbolic link) to delete.', null, 4096),
        ], ['path']);
        $registry->register(new ClosureTool(
            'delete_file',
            'Delete file',
            'Permanently delete a single file or symbolic link inside the workspace. Protected/denied files (config, .env, keys, logs) cannot be deleted. Directories are refused; use delete_directory for them. This action is irreversible.',
            $schema,
            ['delete'],
            function (array $a): array {
                Input::assertKnown($a, ['path']);
                return $this->files->deleteFile(Input::requiredString($a, 'path', 4096, 1));
            },
            self::mutating(true, true)
        ));
    }

    private function registerDeleteDirectory(ToolRegistry $registry): void
    {
        $schema = Schema::object([
            'path' => Schema::string('Workspace-relative path of the directory to delete.', null, 4096),
            'recursive' => Schema::boolean('Required true to delete a non-empty directory. Disabled if security.allow_recursive_delete=false.', false),
        ], ['path']);
        $registry->register(new ClosureTool(
            'delete_directory',
            'Delete directory',
            'Permanently delete a directory inside the workspace. Empty directories can be deleted by default; non-empty directories require recursive=true and security.allow_recursive_delete=true. Aborts if the directory contains protected or denied paths. This action is irreversible.',
            $schema,
            ['delete'],
            function (array $a): array {
                Input::assertKnown($a, ['path', 'recursive']);
                return $this->directories->deleteDirectory(
                    Input::requiredString($a, 'path', 4096, 1),
                    Input::optionalBool($a, 'recursive', false)
                );
            },
            self::mutating(true, true)
        ));
    }
}
