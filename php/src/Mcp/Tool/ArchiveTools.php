<?php

declare(strict_types=1);

namespace Assistant\Mcp\Tool;

use Assistant\Archive\ZipManager;

/**
 * ZIP archive tools. Listing/inspection require "read"; creating/extracting require
 * "write" + "archive"; deleting requires "delete" + "archive".
 */
final class ArchiveTools
{
    public function __construct(private readonly ZipManager $zip)
    {
    }

    public function register(ToolRegistry $registry): void
    {
        $this->registerCreate($registry);
        $this->registerAdd($registry);
        $this->registerList($registry);
        $this->registerInspect($registry);
        $this->registerExtract($registry);
        $this->registerDelete($registry);
    }

    /** @return array<string, bool> */
    private static function annotations(bool $readOnly, bool $destructive, bool $idempotent): array
    {
        return ['readOnlyHint' => $readOnly, 'destructiveHint' => $destructive, 'idempotentHint' => $idempotent, 'openWorldHint' => false];
    }

    private function registerCreate(ToolRegistry $registry): void
    {
        $schema = Schema::object([
            'archive' => Schema::string('Workspace-relative path of the .zip archive to create.', null, 4096),
            'sources' => Schema::stringList('Workspace-relative files and/or directories to include. Symbolic links, protected/denied paths and excluded directories are skipped.', 1000, null, 1),
            'compression_level' => Schema::integer('ZIP compression level 0 (store) to 9 (maximum). Omit for the configured default.', 0, 9),
            'overwrite' => Schema::boolean('Replace the archive if it already exists.', false),
        ], ['archive', 'sources']);
        $registry->register(new ClosureTool(
            'zip_create',
            'Create ZIP archive',
            'Create a new ZIP archive in the workspace from selected files and directories. Only the native PHP zip extension is used. Archive path must end with .zip. Enforces archive.max_archive_entries and archive.max_archive_bytes. Use overwrite=true to replace an existing archive.',
            $schema,
            ['write', 'archive'],
            function (array $a): array {
                Input::assertKnown($a, ['archive', 'sources', 'compression_level', 'overwrite']);
                $level = Input::nullableInt($a, 'compression_level', 0, 9);
                return $this->zip->create(
                    Input::requiredString($a, 'archive', 4096, 1),
                    Input::requiredStringList($a, 'sources', 1000, false),
                    $level,
                    Input::optionalBool($a, 'overwrite', false)
                );
            },
            self::annotations(false, false, false)
        ));
    }

    private function registerAdd(ToolRegistry $registry): void
    {
        $schema = Schema::object([
            'archive' => Schema::string('Workspace-relative path of an existing .zip archive.', null, 4096),
            'sources' => Schema::stringList('Workspace-relative files and/or directories to add. Symbolic links, protected/denied paths and excluded directories are skipped.', 1000, null, 1),
            'compression_level' => Schema::integer('ZIP compression level 0 (store) to 9 (maximum). Omit for the configured default.', 0, 9),
            'overwrite' => Schema::boolean('Replace entries that already exist in the archive with the same name.', false),
        ], ['archive', 'sources']);
        $registry->register(new ClosureTool(
            'zip_add',
            'Add files to ZIP archive',
            'Add files and directories to an existing ZIP archive, optionally replacing entries with the same name when overwrite=true. The update is staged through a temporary copy and finalized atomically. Fails if the resulting archive exceeds archive.max_archive_bytes.',
            $schema,
            ['write', 'archive'],
            function (array $a): array {
                Input::assertKnown($a, ['archive', 'sources', 'compression_level', 'overwrite']);
                $level = Input::nullableInt($a, 'compression_level', 0, 9);
                return $this->zip->add(
                    Input::requiredString($a, 'archive', 4096, 1),
                    Input::requiredStringList($a, 'sources', 1000, false),
                    $level,
                    Input::optionalBool($a, 'overwrite', false)
                );
            },
            self::annotations(false, false, false)
        ));
    }

    private function registerList(ToolRegistry $registry): void
    {
        $schema = Schema::object([
            'archive' => Schema::string('Workspace-relative path of the .zip archive.', null, 4096),
            'page' => Schema::integer('1-based page number.', 1, 100000, 1),
            'limit' => Schema::integer('Entries per page. Omit for the server default.', 1, 5000),
        ], ['archive']);
        $registry->register(new ClosureTool(
            'zip_list',
            'List ZIP archive entries',
            'List entries of a ZIP archive with pagination: name, size, compressed size, timestamps, directory/symlink/encryption flags and safety checks. Does not extract anything.',
            $schema,
            ['read'],
            function (array $a): array {
                Input::assertKnown($a, ['archive', 'page', 'limit']);
                return $this->zip->list(
                    Input::requiredString($a, 'archive', 4096, 1),
                    Input::optionalInt($a, 'page', 1, 1, 100000),
                    Input::optionalInt($a, 'limit', 0, 0, 5000)
                );
            },
            self::annotations(true, false, true)
        ));
    }

    private function registerInspect(ToolRegistry $registry): void
    {
        $schema = Schema::object([
            'archive' => Schema::string('Workspace-relative path of the .zip archive.', null, 4096),
        ], ['archive']);
        $registry->register(new ClosureTool(
            'zip_inspect',
            'Inspect ZIP archive safety',
            'Analyze a ZIP archive before extraction: entry counts, total uncompressed/compressed sizes, compression ratio, largest files, encrypted entries, symlinks, unsafe paths (traversal, absolute paths, backslashes) and whether it fits the configured extraction limits (ZIP bomb protection).',
            $schema,
            ['read'],
            function (array $a): array {
                Input::assertKnown($a, ['archive']);
                return $this->zip->inspect(Input::requiredString($a, 'archive', 4096, 1));
            },
            self::annotations(true, false, true)
        ));
    }

    private function registerExtract(ToolRegistry $registry): void
    {
        $schema = Schema::object([
            'archive' => Schema::string('Workspace-relative path of the .zip archive to extract.', null, 4096),
            'destination' => Schema::string('Workspace-relative destination directory. Defaults to the workspace root.', null, 4096, null, '.'),
            'entries' => Schema::stringList('Optional exact entry names or directory prefixes to extract. Omit to extract all entries.', 5000),
            'overwrite' => Schema::boolean('Replace existing destination files (default false: fail on conflict).', false),
            'create_dirs' => Schema::boolean('Create the destination directory if missing.', true),
        ], ['archive']);
        $registry->register(new ClosureTool(
            'zip_extract',
            'Extract ZIP archive',
            'Safely extract a ZIP archive into the workspace. Every entry is validated first: Zip Slip traversal, absolute or backslash paths, symbolic-link entries and encrypted entries are rejected. Entry count, per-file size, total size and compression-ratio caps prevent ZIP bombs, and bytes written are capped during streaming. Existing files are never overwritten unless overwrite=true. On failure, files created during the extraction are rolled back.',
            $schema,
            ['write', 'archive'],
            function (array $a): array {
                Input::assertKnown($a, ['archive', 'destination', 'entries', 'overwrite', 'create_dirs']);
                $entries = null;
                if (array_key_exists('entries', $a) && $a['entries'] !== null) {
                    $entries = Input::optionalStringList($a, 'entries', [], 5000, false);
                }
                return $this->zip->extract(
                    Input::requiredString($a, 'archive', 4096, 1),
                    Input::optionalString($a, 'destination', '.', 4096),
                    $entries,
                    Input::optionalBool($a, 'overwrite', false),
                    Input::optionalBool($a, 'create_dirs', true)
                );
            },
            self::annotations(false, true, false)
        ));
    }

    private function registerDelete(ToolRegistry $registry): void
    {
        $schema = Schema::object([
            'archive' => Schema::string('Workspace-relative path of the .zip archive to delete.', null, 4096),
        ], ['archive']);
        $registry->register(new ClosureTool(
            'delete_archive',
            'Delete ZIP archive',
            'Permanently delete a .zip archive file from the workspace. Requires both "delete" and "archive" scopes. This action is irreversible.',
            $schema,
            ['delete', 'archive'],
            function (array $a): array {
                Input::assertKnown($a, ['archive']);
                return $this->zip->delete(Input::requiredString($a, 'archive', 4096, 1));
            },
            self::annotations(false, true, true)
        ));
    }
}
