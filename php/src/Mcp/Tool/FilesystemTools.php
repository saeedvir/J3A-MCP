<?php

declare(strict_types=1);

namespace Assistant\Mcp\Tool;

use Assistant\Core\Config;
use Assistant\Filesystem\DirectoryManager;
use Assistant\Filesystem\FileManager;
use Assistant\Filesystem\FileReader;

/**
 * Read-only discovery and reading tools. All require the "read" scope.
 */
final class FilesystemTools
{
    public function __construct(
        private readonly DirectoryManager $directories,
        private readonly FileManager $files,
        private readonly FileReader $reader,
        private readonly Config $config,
    ) {
    }

    public function register(ToolRegistry $registry): void
    {
        $this->registerListDirectory($registry);
        $this->registerListRecursive($registry);
        $this->registerTree($registry);
        $this->registerFileInfo($registry);
        $this->registerDirectoryStats($registry);
        $this->registerEmptyDirectories($registry);
        $this->registerFindFiles($registry);
        $this->registerReadFile($registry);
        $this->registerReadLines($registry);
        $this->registerReadChunk($registry);
    }

    /** @return array<string, bool> */
    public static function readOnly(): array
    {
        return ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
    }

    private function registerListDirectory(ToolRegistry $registry): void
    {
        $schema = Schema::object([
            'path' => Schema::string('Workspace-relative directory to list. Defaults to the workspace root.', null, 4096, null, '.'),
            'page' => Schema::integer('1-based page number.', 1, 100000, 1),
            'limit' => Schema::integer('Items per page. Omit to use the server default; values above the configured maximum are rejected.', 1, 5000),
            'include' => Schema::stringList('Only include entries matching these glob patterns (e.g. ["*.php", "src/**"]).', 200),
            'exclude' => Schema::stringList('Exclude entries matching these glob patterns.', 200),
        ]);
        $registry->register(new ClosureTool(
            'list_directory',
            'List directory',
            'List direct children of a workspace-relative directory (non-recursive). Protected and excluded entries (config, logs, denied paths, .git, vendor, node_modules) are omitted. Supports glob include/exclude filters and pagination.',
            $schema,
            ['read'],
            function (array $a): array {
                Input::assertKnown($a, ['path', 'page', 'limit', 'include', 'exclude']);
                return $this->directories->listDirectory(
                    Input::optionalString($a, 'path', '.', 4096),
                    Input::optionalInt($a, 'page', 1, 1, 100000),
                    Input::optionalInt($a, 'limit', 0, 0, 5000),
                    Input::optionalStringList($a, 'include', [], 200),
                    Input::optionalStringList($a, 'exclude', [], 200),
                );
            },
            self::readOnly()
        ));
    }

    private function registerListRecursive(ToolRegistry $registry): void
    {
        $schema = Schema::object([
            'path' => Schema::string('Workspace-relative directory to scan. Defaults to the workspace root.', null, 4096, null, '.'),
            'max_depth' => Schema::integer('Maximum recursion depth (1-64).', 1, 64, 3),
            'page' => Schema::integer('1-based page number.', 1, 100000, 1),
            'limit' => Schema::integer('Items per page. Omit for the server default.', 1, 5000),
            'include' => Schema::stringList('Only include entries matching these glob patterns.', 200),
            'exclude' => Schema::stringList('Exclude entries matching these glob patterns.', 200),
        ]);
        $registry->register(new ClosureTool(
            'list_directory_recursive',
            'List directory recursively',
            'Recursively list files and directories under a workspace-relative path with depth, size, mtime and pagination. Symbolic links are never followed. Excluded directories (.git, vendor, node_modules, etc.) are skipped.',
            $schema,
            ['read'],
            function (array $a): array {
                Input::assertKnown($a, ['path', 'max_depth', 'page', 'limit', 'include', 'exclude']);
                return $this->directories->listRecursive(
                    Input::optionalString($a, 'path', '.', 4096),
                    Input::optionalInt($a, 'max_depth', 3, 1, 64),
                    Input::optionalInt($a, 'page', 1, 1, 100000),
                    Input::optionalInt($a, 'limit', 0, 0, 5000),
                    Input::optionalStringList($a, 'include', [], 200),
                    Input::optionalStringList($a, 'exclude', [], 200),
                );
            },
            self::readOnly()
        ));
    }

    private function registerTree(ToolRegistry $registry): void
    {
        $schema = Schema::object([
            'path' => Schema::string('Workspace-relative root directory. Defaults to the workspace root.', null, 4096, null, '.'),
            'max_depth' => Schema::integer('Maximum tree depth (1-64).', 1, 64, 3),
            'include' => Schema::stringList('Only keep nodes matching these glob patterns (ancestor directories are retained).', 200),
            'exclude' => Schema::stringList('Exclude nodes matching these glob patterns.', 200),
        ]);
        $registry->register(new ClosureTool(
            'get_directory_tree',
            'Get directory tree',
            'Return a compact nested tree of directories and files for a workspace-relative path. Useful for understanding project structure. Truncates at the configured walk limit and skips excluded directories and symbolic links.',
            $schema,
            ['read'],
            function (array $a): array {
                Input::assertKnown($a, ['path', 'max_depth', 'include', 'exclude']);
                return $this->directories->tree(
                    Input::optionalString($a, 'path', '.', 4096),
                    Input::optionalInt($a, 'max_depth', 3, 1, 64),
                    Input::optionalStringList($a, 'include', [], 200),
                    Input::optionalStringList($a, 'exclude', [], 200),
                );
            },
            self::readOnly()
        ));
    }

    private function registerFileInfo(ToolRegistry $registry): void
    {
        $schema = Schema::object([
            'path' => Schema::string('Workspace-relative file or directory path.', null, 4096),
            'include_sha256' => Schema::boolean('Include the SHA-256 of files up to limits.max_read_bytes.', true),
        ], ['path']);
        $registry->register(new ClosureTool(
            'get_file_info',
            'Get file or directory info',
            'Return metadata for a workspace-relative file or directory: type, size, extension, MIME type, octal permissions, timestamps, binary flag and (for reasonably sized files) SHA-256 digest used for optimistic concurrency in edit tools.',
            $schema,
            ['read'],
            function (array $a): array {
                Input::assertKnown($a, ['path', 'include_sha256']);
                return $this->files->info(
                    Input::requiredString($a, 'path', 4096, 1),
                    Input::optionalBool($a, 'include_sha256', true)
                );
            },
            self::readOnly()
        ));
    }

    private function registerDirectoryStats(ToolRegistry $registry): void
    {
        $schema = Schema::object([
            'path' => Schema::string('Workspace-relative directory. Defaults to the workspace root.', null, 4096, null, '.'),
            'max_depth' => Schema::integer('Maximum depth to include in statistics (1-64).', 1, 64, 10),
        ]);
        $registry->register(new ClosureTool(
            'get_directory_stats',
            'Get directory statistics',
            'Compute file count, directory count, total bytes, per-extension breakdown and empty directories for a workspace-relative path.',
            $schema,
            ['read'],
            function (array $a): array {
                Input::assertKnown($a, ['path', 'max_depth']);
                return $this->directories->stats(
                    Input::optionalString($a, 'path', '.', 4096),
                    Input::optionalInt($a, 'max_depth', 10, 1, 64)
                );
            },
            self::readOnly()
        ));
    }

    private function registerEmptyDirectories(ToolRegistry $registry): void
    {
        $schema = Schema::object([
            'path' => Schema::string('Workspace-relative root directory. Defaults to the workspace root.', null, 4096, null, '.'),
            'max_depth' => Schema::integer('Maximum depth to search (1-64).', 1, 64, 10),
            'page' => Schema::integer('1-based page number.', 1, 100000, 1),
            'limit' => Schema::integer('Items per page. Omit for the server default.', 1, 5000),
            'include' => Schema::stringList('Only include directories matching these glob patterns.', 200),
            'exclude' => Schema::stringList('Exclude directories matching these glob patterns.', 200),
        ]);
        $registry->register(new ClosureTool(
            'find_empty_directories',
            'Find empty directories',
            'Find directories that contain no entries beneath a workspace-relative path, with pagination. Protected and excluded directories are ignored.',
            $schema,
            ['read'],
            function (array $a): array {
                Input::assertKnown($a, ['path', 'max_depth', 'page', 'limit', 'include', 'exclude']);
                return $this->directories->findEmptyDirectories(
                    Input::optionalString($a, 'path', '.', 4096),
                    Input::optionalInt($a, 'max_depth', 10, 1, 64),
                    Input::optionalInt($a, 'page', 1, 1, 100000),
                    Input::optionalInt($a, 'limit', 0, 0, 5000),
                    Input::optionalStringList($a, 'include', [], 200),
                    Input::optionalStringList($a, 'exclude', [], 200),
                );
            },
            self::readOnly()
        ));
    }

    private function registerFindFiles(ToolRegistry $registry): void
    {
        $schema = Schema::object([
            'path' => Schema::string('Workspace-relative directory to search. Defaults to the workspace root.', null, 4096, null, '.'),
            'name_pattern' => Schema::nullableString('Optional glob matched against file names, e.g. "*.php" or "config.*".', 255),
            'extensions' => Schema::stringList('Optional file extensions to include, with or without leading dot (e.g. ["php", ".md"]).', 100),
            'max_depth' => Schema::integer('Maximum recursion depth (1-64).', 1, 64, 10),
            'page' => Schema::integer('1-based page number.', 1, 100000, 1),
            'limit' => Schema::integer('Items per page. Omit for the server default.', 1, 5000),
            'include' => Schema::stringList('Only include files matching these glob patterns.', 200),
            'exclude' => Schema::stringList('Exclude files matching these glob patterns.', 200),
        ]);
        $registry->register(new ClosureTool(
            'find_files',
            'Find files by name',
            'Find files under a workspace-relative path by name glob, extension list and glob filters, with depth limit and pagination. Excluded directories and symbolic links are skipped.',
            $schema,
            ['read'],
            function (array $a): array {
                Input::assertKnown($a, ['path', 'name_pattern', 'extensions', 'max_depth', 'page', 'limit', 'include', 'exclude']);
                return $this->directories->findFiles(
                    Input::optionalString($a, 'path', '.', 4096),
                    Input::nullableString($a, 'name_pattern', 255),
                    Input::optionalStringList($a, 'extensions', [], 100),
                    Input::optionalInt($a, 'max_depth', 10, 1, 64),
                    Input::optionalInt($a, 'page', 1, 1, 100000),
                    Input::optionalInt($a, 'limit', 0, 0, 5000),
                    Input::optionalStringList($a, 'include', [], 200),
                    Input::optionalStringList($a, 'exclude', [], 200),
                );
            },
            self::readOnly()
        ));
    }

    private function registerReadFile(ToolRegistry $registry): void
    {
        $schema = Schema::object([
            'path' => Schema::string('Workspace-relative path of the text file to read.', null, 4096),
        ], ['path']);
        $registry->register(new ClosureTool(
            'read_file',
            'Read file',
            'Read a UTF-8 text file (up to limits.max_read_bytes) and return its content, line count, size, mtime and SHA-256. Binary files are refused; use read_file_lines for specific line ranges or read_file_chunk for large text files. Pass the returned sha256 as expected_sha256 to edit tools for safe concurrent edits.',
            $schema,
            ['read'],
            function (array $a): array {
                Input::assertKnown($a, ['path']);
                return $this->reader->read(Input::requiredString($a, 'path', 4096, 1));
            },
            self::readOnly()
        ));
    }

    private function registerReadLines(ToolRegistry $registry): void
    {
        $schema = Schema::object([
            'path' => Schema::string('Workspace-relative path of the text file.', null, 4096),
            'start_line' => Schema::integer('First line to return (1-based, inclusive).', 1),
            'end_line' => Schema::integer('Last line to return (1-based, inclusive). Omit to read through the last line.', 1),
        ], ['path', 'start_line']);
        $registry->register(new ClosureTool(
            'read_file_lines',
            'Read file lines',
            'Read a 1-based inclusive range of lines from a UTF-8 text file. Returns numbered lines and total line count. Entire file must fit within limits.max_read_bytes.',
            $schema,
            ['read'],
            function (array $a): array {
                Input::assertKnown($a, ['path', 'start_line', 'end_line']);
                return $this->reader->readLines(
                    Input::requiredString($a, 'path', 4096, 1),
                    Input::requiredInt($a, 'start_line', 1),
                    Input::nullableInt($a, 'end_line', 1)
                );
            },
            self::readOnly()
        ));
    }

    private function registerReadChunk(ToolRegistry $registry): void
    {
        $schema = Schema::object([
            'path' => Schema::string('Workspace-relative path of the text file.', null, 4096),
            'offset_bytes' => Schema::integer('Byte offset to start reading from (must be on a UTF-8 character boundary).', 0),
            'length_bytes' => Schema::integer('Number of bytes to read (bounded by limits.max_chunk_bytes). Omit for up to 64 KiB.', 1, 16777216),
        ], ['path', 'offset_bytes']);
        $registry->register(new ClosureTool(
            'read_file_chunk',
            'Read file chunk',
            'Read a byte range from a large UTF-8 text file (up to limits.max_chunked_file_bytes) without splitting multi-byte characters. Returns next_offset (null at EOF) so the file can be streamed chunk by chunk. Binary files are refused.',
            $schema,
            ['read'],
            function (array $a): array {
                Input::assertKnown($a, ['path', 'offset_bytes', 'length_bytes']);
                $length = Input::optionalInt($a, 'length_bytes', 0, 0, 16777216);
                if ($length === 0) {
                    $length = min(65536, (int) $this->config->get('limits.max_chunk_bytes'));
                }
                return $this->reader->readChunk(
                    Input::requiredString($a, 'path', 4096, 1),
                    Input::requiredInt($a, 'offset_bytes', 0),
                    $length
                );
            },
            self::readOnly()
        ));
    }
}
