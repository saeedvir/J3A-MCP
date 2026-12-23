<?php

declare(strict_types=1);

namespace Assistant\Archive;

use Assistant\Core\Config;
use Assistant\Exception\ConflictException;
use Assistant\Exception\NotFoundException;
use Assistant\Exception\ToolException;
use Assistant\Filesystem\PathFilter;
use Assistant\Filesystem\TextFile;
use Assistant\Logging\AuditLogger;
use Assistant\Security\PathGuard;
use ZipArchive;

/**
 * ZIP archive service built on PHP's native ZipArchive extension.
 * Extraction validates every selected entry before writing, rejects traversal, absolute paths,
 * symbolic links, encrypted entries, oversized/ratio-abnormal entries (ZIP bombs), and overwrites
 * outside the workspace. No shell commands or external binaries are used.
 */
final class ZipManager
{
    public function __construct(
        private readonly PathGuard $guard,
        private readonly Config $config,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * @param list<string> $sources
     */
    public function create(string $archive, array $sources, ?int $level = null, bool $overwrite = false): array
    {
        $this->requireZip();
        $level = $this->level($level);
        $archiveAbs = $this->archiveWriteTarget($archive, $overwrite, true);
        if ($sources === []) {
            throw new ToolException('sources must contain at least one file or directory.');
        }
        $tmp = $this->tempPath($archiveAbs);
        $zip = new ZipArchive();
        $opened = $zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if ($opened !== true) {
            throw new ToolException('Unable to create ZIP archive (error code ' . (string) $opened . ').');
        }
        try {
            $skipped = 0;
            $entries = $this->collectSources($sources, [$archiveAbs], basename($archiveAbs) . '.tmp.', $skipped, true);
            $this->addEntriesToZip($zip, $entries, $level);
            if (!$zip->close()) {
                throw new ToolException('Unable to finalize ZIP archive.');
            }
        } catch (\Throwable $e) {
            @$zip->close();
            @unlink($tmp);
            throw $e;
        }
        $this->finalizeArchive($tmp, $archiveAbs, $level);
        $files = count(array_filter($entries, static fn (array $e): bool => $e['type'] === 'file'));
        return [
            'archive' => $this->guard->relative($archiveAbs),
            'created' => true,
            'files_added' => $files,
            'directories_added' => count($entries) - $files,
            'entries_added' => count($entries),
            'bytes_added' => array_sum(array_column($entries, 'size')),
            'archive_bytes' => (int) filesize($archiveAbs),
            'compression_level' => $level,
            'skipped_symlinks' => $skipped,
        ];
    }

    /**
     * @param list<string> $sources
     */
    public function add(string $archive, array $sources, ?int $level = null, bool $overwrite = false): array
    {
        $this->requireZip();
        $level = $this->level($level);
        [$zip, $archiveAbs] = $this->openRead($archive);
        if ($sources === []) {
            $zip->close();
            throw new ToolException('sources must contain at least one file or directory.');
        }
        $tmp = $this->tempPath($archiveAbs);
        try {
            if (!@copy($archiveAbs, $tmp)) {
                throw new ToolException('Unable to stage archive for update.');
            }
            $work = new ZipArchive();
            $opened = $work->open($tmp, ZipArchive::CREATE);
            if ($opened !== true) {
                $zip->close();
                throw new ToolException('Unable to open archive for update.');
            }
            $skipped = 0;
            $newEntries = $this->collectSources($sources, [$archiveAbs], basename($archiveAbs) . '.tmp.', $skipped, false);
            $existing = [];
            for ($i = 0; $i < $work->numFiles; $i++) {
                $name = $work->getNameIndex($i);
                if ($name !== false) {
                    $existing[rtrim($name, '/')] = str_ends_with($name, '/') ? 'dir' : 'file';
                }
            }
            $conflicts = [];
            foreach ($newEntries as $entry) {
                $key = rtrim($entry['name'], '/');
                if (isset($existing[$key]) && !($existing[$key] === 'dir' && $entry['type'] === 'dir')) {
                    $conflicts[] = $key;
                }
            }
            if ($conflicts !== [] && !$overwrite) {
                $work->close();
                throw new ConflictException(sprintf(
                    'Archive already contains %d selected path(s), e.g. %s. Set overwrite=true or choose other sources.',
                    count($conflicts),
                    implode(', ', array_slice($conflicts, 0, 5))
                ));
            }
            $added = 0;
            $overwritten = 0;
            foreach ($newEntries as $entry) {
                $key = rtrim($entry['name'], '/');
                if (isset($existing[$key])) {
                    if ($existing[$key] === 'dir' && $entry['type'] === 'dir') {
                        continue;
                    }
                    // Remove old entry (and its trailing-slash variant if any).
                    for ($i = $work->numFiles - 1; $i >= 0; $i--) {
                        $existingName = $work->getNameIndex($i);
                        if ($existingName !== false && rtrim($existingName, '/') === $key) {
                            $work->deleteIndex($i);
                        }
                    }
                    unset($existing[$key]);
                    $overwritten++;
                }
                $this->addOne($work, $entry, $level);
                $existing[$key] = $entry['type'];
                $added++;
            }
            if (!$work->close()) {
                throw new ToolException('Unable to finalize updated ZIP archive.');
            }
        } catch (\Throwable $e) {
            @$zip->close();
            @unlink($tmp);
            throw $e;
        }
        $zip->close();
        $this->finalizeArchive($tmp, $archiveAbs, $level);
        return [
            'archive' => $this->guard->relative($archiveAbs),
            'entries_added' => $added,
            'entries_overwritten' => $overwritten,
            'archive_bytes' => (int) filesize($archiveAbs),
            'compression_level' => $level,
            'skipped_symlinks' => $skipped,
        ];
    }

    public function list(string $archive, int $page = 1, int $limit = 0): array
    {
        $this->requireZip();
        [$zip, $archiveAbs] = $this->openRead($archive);
        try {
            $total = $zip->numFiles;
            $maxLimit = (int) $this->config->get('limits.pagination.max_limit');
            $limit = $limit === 0 ? (int) $this->config->get('limits.pagination.default_limit') : $limit;
            if ($limit < 1 || $limit > $maxLimit) {
                throw new ToolException(sprintf('limit must be between 1 and %d.', $maxLimit));
            }
            if ($page < 1 || $page > 100000) {
                throw new ToolException('page must be between 1 and 100000.');
            }
            $offset = ($page - 1) * $limit;
            $items = [];
            for ($i = $offset; $i < min($total, $offset + $limit); $i++) {
                $stat = $zip->statIndex($i);
                if ($stat === false) {
                    throw new ToolException('Unable to read archive entry metadata.');
                }
                $items[] = $this->entryInfo($zip, $i, $stat);
            }
            $summary = $this->archiveSummary($zip, $archiveAbs);
            $hasMore = ($offset + count($items)) < $total;
            return [
                'archive' => $this->guard->relative($archiveAbs),
                'archive_bytes' => $summary['archive_bytes'],
                'entry_count' => $summary['entry_count'],
                'items' => $items,
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'returned' => count($items),
                'has_more' => $hasMore,
                'next_page' => $hasMore ? $page + 1 : null,
            ];
        } finally {
            $zip->close();
        }
    }

    public function inspect(string $archive): array
    {
        $this->requireZip();
        [$zip, $archiveAbs] = $this->openRead($archive);
        try {
            $totalUncompressed = 0;
            $totalCompressed = 0;
            $files = 0;
            $dirs = 0;
            $encrypted = 0;
            $symlinks = 0;
            $unsafe = [];
            $largest = [];
            $total = $zip->numFiles;
            for ($i = 0; $i < $total; $i++) {
                $stat = $zip->statIndex($i);
                if ($stat === false) {
                    continue;
                }
                $info = $this->entryInfo($zip, $i, $stat);
                if ($info['is_directory']) {
                    $dirs++;
                } else {
                    $files++;
                    $totalUncompressed += $info['size'];
                    $largest[] = ['name' => $info['name'], 'size' => $info['size']];
                }
                $totalCompressed += $info['compressed_size'];
                $encrypted += $info['encrypted'] ? 1 : 0;
                $symlinks += $info['is_symlink'] ? 1 : 0;
                if (!$info['safe_path'] && count($unsafe) < 20) {
                    $unsafe[] = ['name' => $info['name'], 'reason' => $info['unsafe_reason']];
                }
            }
            usort($largest, static fn (array $a, array $b): int => $b['size'] <=> $a['size']);
            $ratio = $totalCompressed > 0 ? round($totalUncompressed / $totalCompressed, 2) : ($totalUncompressed > 0 ? null : 0.0);
            $maxRatio = (int) $this->config->get('archive.max_compression_ratio');
            $ratioMin = (int) $this->config->get('archive.ratio_check_min_bytes');
            $issues = [];
            if ($unsafe !== []) {
                $issues[] = 'unsafe_entry_paths';
            }
            if ($symlinks > 0) {
                $issues[] = 'symbolic_link_entries';
            }
            if ($encrypted > 0) {
                $issues[] = 'encrypted_entries';
            }
            if ($total > (int) $this->config->get('archive.max_extract_entries')) {
                $issues[] = 'entry_count_exceeds_extract_limit';
            }
            if ($totalUncompressed > (int) $this->config->get('archive.max_extract_bytes')) {
                $issues[] = 'uncompressed_size_exceeds_extract_limit';
            }
            if ($ratioMin > 0 && $totalUncompressed >= $ratioMin && $this->ratioExceeded($totalUncompressed, $totalCompressed, $maxRatio, $ratioMin)) {
                $issues[] = 'compression_ratio_exceeds_limit';
            }
            $filesArr = array_slice($largest, 0, 5);
            return [
                'archive' => $this->guard->relative($archiveAbs),
                'archive_bytes' => (int) filesize($archiveAbs),
                'archive_sha256' => hash_file('sha256', $archiveAbs) ?: null,
                'entry_count' => $total,
                'file_entries' => $files,
                'directory_entries' => $dirs,
                'total_uncompressed_bytes' => $totalUncompressed,
                'total_compressed_bytes' => $totalCompressed,
                'compression_ratio' => $ratio,
                'encrypted_entries' => $encrypted,
                'symlink_entries' => $symlinks,
                'unsafe_entries' => $unsafe,
                'largest_files' => $filesArr,
                'extract_limits' => [
                    'max_extract_entries' => (int) $this->config->get('archive.max_extract_entries'),
                    'max_extract_bytes' => (int) $this->config->get('archive.max_extract_bytes'),
                    'max_extract_file_bytes' => (int) $this->config->get('archive.max_extract_file_bytes'),
                    'max_compression_ratio' => $maxRatio,
                    'ratio_check_min_bytes' => $ratioMin,
                ],
                'safe_to_extract' => $issues === [],
                'issues' => $issues,
            ];
        } finally {
            $zip->close();
        }
    }

    /**
     * @param list<string>|null $entries Exact entry names (or directory prefixes) to extract; null extracts everything.
     */
    public function extract(
        string $archive,
        string $destination,
        ?array $entries = null,
        bool $overwrite = false,
        bool $createDirs = true,
    ): array {
        $this->requireZip();
        if ($entries !== null && $entries === []) {
            throw new ToolException('entries must not be empty when provided; omit it to extract the whole archive.');
        }
        [$zip, $archiveAbs] = $this->openRead($archive);
        $createdDirs = [];
        $writtenFiles = [];
        try {
            $destAbs = $this->guard->resolveForWrite($destination, true);
            if (file_exists($destAbs) && !is_dir($destAbs)) {
                throw new ToolException('Extraction destination exists and is not a directory.');
            }
            if (!file_exists($destAbs) && !$createDirs) {
                throw new NotFoundException('Extraction destination does not exist (set create_dirs=true to create it).');
            }
            $destRel = $this->guard->relative($destAbs);

            $maxEntries = (int) $this->config->get('archive.max_extract_entries');
            $maxBytes = (int) $this->config->get('archive.max_extract_bytes');
            $maxFile = (int) $this->config->get('archive.max_extract_file_bytes');
            $maxRatio = (int) $this->config->get('archive.max_compression_ratio');
            $ratioMin = (int) $this->config->get('archive.ratio_check_min_bytes');
            $total = $zip->numFiles;

            // Phase 1: inspect every entry (safety of unselected entries matters too).
            $all = [];
            for ($i = 0; $i < $total; $i++) {
                $stat = $zip->statIndex($i);
                if ($stat === false) {
                    throw new ToolException('Archive entry metadata is unreadable.');
                }
                $info = $this->entryInfo($zip, $i, $stat);
                if (!$info['safe_path']) {
                    throw new ToolException(sprintf('Unsafe archive entry rejected (%s): %s', $info['unsafe_reason'], $info['name']));
                }
                if ($info['is_symlink']) {
                    throw new ToolException(sprintf('Archive contains a symbolic link entry, which is not allowed: %s', $info['name']));
                }
                $all[$i] = $info;
            }

            // Phase 2: selection.
            $selected = [];
            if ($entries === null) {
                $selected = $all;
            } else {
                $wanted = [];
                foreach ($entries as $entry) {
                    if (!is_string($entry) || trim($entry) === '') {
                        throw new ToolException('entries must contain non-empty entry names.');
                    }
                    $wanted[] = rtrim(str_replace('\\', '/', $entry), '/');
                }
                $found = array_fill_keys($wanted, false);
                foreach ($all as $i => $info) {
                    $norm = rtrim($info['name'], '/');
                    foreach ($wanted as $w) {
                        if ($norm === $w || str_starts_with($norm, $w . '/')) {
                            $selected[$i] = $info;
                            $found[$w] = true;
                        }
                    }
                }
                foreach ($found as $w => $wasFound) {
                    if (!$wasFound) {
                        throw new ToolException(sprintf('Selected entry not found in archive: %s', $w));
                    }
                }
            }
            if (count($selected) > $maxEntries) {
                throw new ToolException(sprintf('Selected entries (%d) exceed archive.max_extract_entries (%d).', count($selected), $maxEntries));
            }

            // Phase 3: limits, ratio checks and target preflight.
            $selectedBytes = 0;
            $selectedCompressed = 0;
            $targetMap = [];
            $parents = [];
            $filesToExtract = [];
            $dirsToCreate = [];
            foreach ($selected as $info) {
                if ($info['encrypted'] && !$info['is_directory']) {
                    throw new ToolException(sprintf('Encrypted entry cannot be extracted (encryption is unsupported): %s', $info['name']));
                }
                if ($info['is_directory']) {
                    $relInDest = rtrim($info['name'], '/');
                } else {
                    if ($info['size'] > $maxFile) {
                        throw new ToolException(sprintf('Entry %s is %d bytes, exceeding archive.max_extract_file_bytes (%d).', $info['name'], $info['size'], $maxFile));
                    }
                    $selectedBytes += $info['size'];
                    $selectedCompressed += $info['compressed_size'];
                    $relInDest = $info['name'];
                    if ($this->ratioExceeded($info['size'], $info['compressed_size'], $maxRatio, $ratioMin)) {
                        throw new ToolException(sprintf('Entry %s has a suspicious compression ratio (possible ZIP bomb).', $info['name']));
                    }
                }
                $relInDest = str_replace('\\', '/', $relInDest);
                $type = $info['is_directory'] ? 'dir' : 'file';
                if (isset($targetMap[$relInDest])) {
                    if ($targetMap[$relInDest] === 'dir' && $type === 'dir') {
                        continue;
                    }
                    throw new ToolException(sprintf('Archive contains conflicting entries for path: %s', $relInDest));
                }
                // Check ancestors for an existing file target.
                $parent = dirname($relInDest);
                while ($parent !== '.' && $parent !== '' && $parent !== '/') {
                    if (($targetMap[$parent] ?? null) === 'file') {
                        throw new ToolException(sprintf('Archive entry %s conflicts with file entry %s.', $relInDest, $parent));
                    }
                    $parents[$parent] = true;
                    $parent = dirname($parent);
                }
                if ($type === 'file' && isset($parents[$relInDest])) {
                    throw new ToolException(sprintf('Archive file entry %s conflicts with child entries beneath it.', $relInDest));
                }
                $targetMap[$relInDest] = $type;

                $fullRel = $destRel === '.' ? $relInDest : $destRel . '/' . $relInDest;
                $targetAbs = $this->guard->resolveForWrite($fullRel);
                $target = $this->guard->relative($targetAbs);
                if ($type === 'dir') {
                    if (file_exists($targetAbs) && !is_dir($targetAbs)) {
                        throw new ConflictException(sprintf('Cannot create directory %s: a file exists there.', $target));
                    }
                    $dirsToCreate[] = ['index' => $info['index'], 'entry' => $info['name'], 'target' => $target];
                } else {
                    if (file_exists($targetAbs) && is_dir($targetAbs)) {
                        throw new ConflictException(sprintf('Cannot extract file %s: a directory exists there.', $target));
                    }
                    if (file_exists($targetAbs) && !$overwrite) {
                        throw new ConflictException(sprintf('Refusing to overwrite existing file: %s (set overwrite=true).', $target));
                    }
                    $filesToExtract[] = $info + ['target_abs' => $targetAbs, 'target_rel' => $target];
                }
            }
            if ($selectedBytes > $maxBytes) {
                throw new ToolException(sprintf('Selected uncompressed size (%d bytes) exceeds archive.max_extract_bytes (%d).', $selectedBytes, $maxBytes));
            }
            if ($ratioMin > 0 && $selectedBytes >= $ratioMin && $this->ratioExceeded($selectedBytes, $selectedCompressed, $maxRatio, $ratioMin)) {
                throw new ToolException('Selected entries have a suspicious total compression ratio (possible ZIP bomb).');
            }

            // Phase 4: materialize.
            $ensureDir = function (string $dirAbs) use (&$createdDirs): void {
                if (is_dir($dirAbs)) {
                    return;
                }
                $missing = [];
                $cursor = $dirAbs;
                while (!is_dir($cursor)) {
                    $missing[] = $cursor;
                    $parent = dirname($cursor);
                    if ($parent === $cursor) {
                        break;
                    }
                    $cursor = $parent;
                }
                if (!@mkdir($dirAbs, 0755, true) && !is_dir($dirAbs)) {
                    throw new ToolException('Unable to create extraction directory.');
                }
                foreach (array_reverse($missing) as $created) {
                    if (!in_array($created, $createdDirs, true)) {
                        $createdDirs[] = $created;
                    }
                }
            };
            $ensureDir($destAbs);

            $extracted = [];
            $dirCount = 0;
            foreach ($dirsToCreate as $dir) {
                $ensureDir($this->guard->resolveForWrite($dir['target']));
                $dirCount++;
                $extracted[] = ['entry' => $dir['entry'], 'path' => $dir['target'], 'type' => 'directory'];
            }

            $bytesWritten = 0;
            $maxTime = (int) $this->config->get('limits.max_execution_seconds');
            foreach ($filesToExtract as $info) {
                if ($maxTime > 0 && (microtime(true) - ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true))) > $maxTime) {
                    throw new ToolException('Extraction exceeded the configured execution time limit.');
                }
                $targetAbs = $info['target_abs'];
                $ensureDir(dirname($targetAbs));
                $stream = $zip->getStream($info['name']);
                if ($stream === false) {
                    throw new ToolException(sprintf('Unable to read archive entry: %s', $info['name']));
                }
                $tmp = dirname($targetAbs) . '/.' . basename($targetAbs) . '.tmp.' . bin2hex(random_bytes(6));
                $out = @fopen($tmp, 'xb');
                if ($out === false) {
                    fclose($stream);
                    throw new ToolException(sprintf('Unable to create temporary file while extracting: %s', $info['name']));
                }
                $entryBytes = 0;
                try {
                    while (!feof($stream)) {
                        $buffer = fread($stream, 16384);
                        if ($buffer === false) {
                            throw new ToolException(sprintf('Failed reading archive entry: %s', $info['name']));
                        }
                        if ($buffer === '') {
                            continue;
                        }
                        $entryBytes += strlen($buffer);
                        if ($entryBytes > $info['size']) {
                            throw new ToolException(sprintf('Entry %s produced more data than declared (possible ZIP bomb).', $info['name']));
                        }
                        if ($entryBytes > $maxFile || ($bytesWritten + $entryBytes) > $maxBytes) {
                            throw new ToolException(sprintf('Extraction of %s exceeded configured size limits.', $info['name']));
                        }
                        $offset = 0;
                        $len = strlen($buffer);
                        while ($offset < $len) {
                            $written = fwrite($out, substr($buffer, $offset));
                            if ($written === false || $written === 0) {
                                throw new ToolException(sprintf('Unable to write extracted data for: %s', $info['name']));
                            }
                            $offset += $written;
                        }
                    }
                    if ($entryBytes !== $info['size']) {
                        throw new ToolException(sprintf('Entry %s size mismatch (corrupt archive).', $info['name']));
                    }
                } catch (\Throwable $e) {
                    fclose($stream);
                    fclose($out);
                    @unlink($tmp);
                    throw $e;
                }
                fclose($stream);
                fclose($out);
                @chmod($tmp, 0644);
                if (!@rename($tmp, $targetAbs)) {
                    if (file_exists($targetAbs) && is_file($targetAbs) && @unlink($targetAbs) && @rename($tmp, $targetAbs)) {
                        // Windows overwrite fallback succeeded.
                    } else {
                        @unlink($tmp);
                        throw new ToolException(sprintf('Unable to finalize extracted file: %s', $info['target_rel']));
                    }
                }
                $writtenFiles[] = $targetAbs;
                $bytesWritten += $entryBytes;
                $extracted[] = [
                    'entry' => $info['name'],
                    'path' => $info['target_rel'],
                    'type' => 'file',
                    'bytes' => $entryBytes,
                ];
            }
            $zip->close();

            $this->audit->record('archive.extracted', [
                'archive' => $this->guard->relative($archiveAbs),
                'destination' => $destRel,
                'files' => count($filesToExtract),
                'directories' => $dirCount,
                'bytes' => $bytesWritten,
            ], 'info');

            return [
                'archive' => $this->guard->relative($archiveAbs),
                'destination' => $destRel,
                'entries_extracted' => count($extracted),
                'files_extracted' => count($filesToExtract),
                'directories_created' => $dirCount,
                'bytes_written' => $bytesWritten,
                'extracted' => $extracted,
            ];
        } catch (\Throwable $e) {
            foreach (array_reverse($writtenFiles) as $file) {
                @unlink($file);
            }
            foreach (array_reverse($createdDirs) as $dir) {
                @rmdir($dir);
            }
            try {
                $zip->close();
            } catch (\Throwable) {
            }
            throw $e;
        }
    }

    public function delete(string $archive): array
    {
        $abs = $this->guard->resolveExisting($archive, false);
        $this->assertZipExtension($archive);
        if (!is_file($abs)) {
            throw new ToolException('Archive path is not a regular file.');
        }
        $relative = $this->guard->relative($abs);
        if (!@unlink($abs)) {
            throw new ToolException(sprintf('Unable to delete archive: %s', $relative));
        }
        return ['archive' => $relative, 'deleted' => true];
    }

    private function requireZip(): void
    {
        if (!class_exists(ZipArchive::class)) {
            throw new ToolException('PHP zip extension (ZipArchive) is not available on this server; archive operations are unsupported.');
        }
    }

    private function level(?int $level): int
    {
        $level ??= (int) $this->config->get('archive.compression_level');
        if ($level < 0 || $level > 9) {
            throw new ToolException('compression_level must be between 0 and 9.');
        }
        return $level;
    }

    private function assertZipExtension(string $path): void
    {
        $clean = strtolower(trim($path, " \t\n\r\0\x0B\"'"));
        if (!str_ends_with($clean, '.zip')) {
            throw new ToolException('Archive path must use the .zip extension.');
        }
    }

    private function archiveWriteTarget(string $archive, bool $overwrite, bool $mustNotBeDir = true): string
    {
        $this->assertZipExtension($archive);
        $abs = $this->guard->resolveForWrite($archive);
        if (file_exists($abs) && $mustNotBeDir && is_dir($abs)) {
            throw new ToolException('Archive path is a directory.');
        }
        if (file_exists($abs) && !$overwrite) {
            throw new ConflictException(sprintf('Archive already exists: %s (set overwrite=true to replace it).', $this->guard->relative($abs)));
        }
        $parent = dirname($abs);
        if (!is_dir($parent) && !@mkdir($parent, 0755, true) && !is_dir($parent)) {
            throw new ToolException('Unable to create archive parent directory.');
        }
        return $abs;
    }

    /**
     * @return array{0: ZipArchive, 1: string}
     */
    private function openRead(string $archive): array
    {
        $this->assertZipExtension($archive);
        $abs = $this->guard->resolveExisting($archive, false);
        if (!is_file($abs)) {
            throw new ToolException('Archive path is not a regular file.');
        }
        $maxArchive = (int) $this->config->get('archive.max_archive_bytes');
        $size = filesize($abs);
        if ($size !== false && $size > $maxArchive) {
            throw new ToolException(sprintf('Archive is %d bytes, exceeding archive.max_archive_bytes (%d).', $size, $maxArchive));
        }
        $zip = new ZipArchive();
        $opened = $zip->open($abs, ZipArchive::RDONLY);
        if ($opened !== true) {
            throw new ToolException('File is not a valid ZIP archive (error code ' . (string) $opened . ').');
        }
        $maxEntries = (int) $this->config->get('archive.max_archive_entries');
        if ($zip->numFiles > $maxEntries) {
            $zip->close();
            throw new ToolException(sprintf('Archive contains %d entries, exceeding archive.max_archive_entries (%d).', $zip->numFiles, $maxEntries));
        }
        return [$zip, $abs];
    }

    private function tempPath(string $archiveAbs): string
    {
        return dirname($archiveAbs) . '/.' . basename($archiveAbs) . '.tmp.' . bin2hex(random_bytes(8));
    }

    private function finalizeArchive(string $tmp, string $archiveAbs, int $level): void
    {
        clearstatcache(true, $tmp);
        $maxArchive = (int) $this->config->get('archive.max_archive_bytes');
        if (is_file($tmp) && filesize($tmp) > $maxArchive) {
            @unlink($tmp);
            throw new ToolException(sprintf('Resulting archive exceeds archive.max_archive_bytes (%d).', $maxArchive));
        }
        if (!@rename($tmp, $archiveAbs)) {
            if (file_exists($archiveAbs) && is_file($archiveAbs) && @unlink($archiveAbs) && @rename($tmp, $archiveAbs)) {
                // Windows replace fallback.
            } else {
                @unlink($tmp);
                throw new ToolException('Unable to finalize archive file.');
            }
        }
        clearstatcache(true, $archiveAbs);
    }

    /**
     * Collect file/directory entries from workspace sources.
     *
     * @param list<string> $sources
     * @param list<string> $skipAbsolute
     * @return list<array{name: string, abs: string, type: string, size: int}>
     */
    private function collectSources(array $sources, array $skipAbsolute, string $tempPrefix, int &$skippedSymlinks, bool $skipSelfSource): array
    {
        $entries = [];
        $seen = [];
        $maxEntries = (int) $this->config->get('archive.max_archive_entries');
        $filter = new PathFilter([], [], $this->config);
        $add = function (string $name, string $abs, string $type, int $size) use (&$entries, &$seen, $maxEntries): void {
            $key = rtrim($name, '/');
            if (isset($seen[$key])) {
                if ($seen[$key] === 'dir' && $type === 'dir') {
                    return;
                }
                throw new ToolException(sprintf('Duplicate archive entry name from sources: %s', $key));
            }
            if (count($entries) >= $maxEntries) {
                throw new ToolException(sprintf('Archive would exceed archive.max_archive_entries (%d).', $maxEntries));
            }
            $seen[$key] = $type;
            $entries[] = ['name' => $name, 'abs' => $abs, 'type' => $type, 'size' => $size];
        };

        foreach ($sources as $source) {
            $srcAbs = $this->guard->resolveEntry($source, true);
            if (is_link($srcAbs)) {
                $skippedSymlinks++;
                continue;
            }
            $srcRel = $this->guard->relative($srcAbs);
            if (in_array($srcAbs, $skipAbsolute, true)) {
                if ($skipSelfSource) {
                    throw new ToolException('An archive cannot include itself as a source.');
                }
                continue;
            }
            if (is_file($srcAbs)) {
                $add($srcRel, $srcAbs, 'file', (int) filesize($srcAbs));
                continue;
            }
            if (!is_dir($srcAbs)) {
                throw new ToolException(sprintf('Unsupported source type: %s', $srcRel));
            }
            if ($srcRel !== '.') {
                $add($srcRel . '/', $srcAbs, 'dir', 0);
            }
            $walk = function (string $dirAbs) use (&$walk, $add, $skipAbsolute, $tempPrefix, &$skippedSymlinks, $filter): void {
                $names = @scandir($dirAbs);
                if ($names === false) {
                    throw new ToolException('Unable to read source directory.');
                }
                foreach ($names as $name) {
                    if ($name === '.' || $name === '..') {
                        continue;
                    }
                    $abs = $dirAbs . '/' . $name;
                    $rel = $this->guard->relative($abs);
                    if (in_array($abs, $skipAbsolute, true) || str_starts_with($name, $tempPrefix)) {
                        continue;
                    }
                    if ($this->guard->isProtected($abs) || $this->guard->isDeniedRelative($rel)) {
                        continue;
                    }
                    if (is_link($abs)) {
                        $skippedSymlinks++;
                        continue;
                    }
                    if (is_dir($abs)) {
                        if ($filter->isExcludedDirectory($rel, $name)) {
                            continue;
                        }
                        $add($rel . '/', $abs, 'dir', 0);
                        $walk($abs);
                    } elseif (is_file($abs)) {
                        if ($filter->isExcludedFile($rel, $name)) {
                            continue;
                        }
                        $add($rel, $abs, 'file', (int) filesize($abs));
                    }
                }
            };
            $walk($srcAbs);
        }
        return $entries;
    }

    /**
     * @param list<array{name: string, abs: string, type: string, size: int}> $entries
     */
    private function addEntriesToZip(ZipArchive $zip, array $entries, int $level): void
    {
        foreach ($entries as $entry) {
            $this->addOne($zip, $entry, $level);
        }
    }

    /**
     * @param array{name: string, abs: string, type: string, size: int} $entry
     */
    private function addOne(ZipArchive $zip, array $entry, int $level): void
    {
        if ($entry['type'] === 'dir') {
            if (!$zip->addEmptyDir(rtrim($entry['name'], '/'))) {
                throw new ToolException(sprintf('Unable to add directory to archive: %s', $entry['name']));
            }
            return;
        }
        if (!$zip->addFile($entry['abs'], $entry['name'])) {
            throw new ToolException(sprintf('Unable to add file to archive: %s', $entry['name']));
        }
        if (!method_exists($zip, 'setCompressionName')) {
            return;
        }
        $method = $level === 0 ? ZipArchive::CM_STORE : ZipArchive::CM_DEFLATE;
        if (!$zip->setCompressionName($entry['name'], $method, $level)) {
            throw new ToolException(sprintf('Unable to set compression for: %s', $entry['name']));
        }
    }

    /**
     * @param array<string, mixed> $stat
     * @return array<string, mixed>
     */
    private function entryInfo(ZipArchive $zip, int $index, array $stat): array
    {
        $name = (string) ($stat['name'] ?? '');
        $check = $this->checkEntryName($name);
        [$isSymlink, $isDirByMode] = $this->externalType($zip, $index);
        $isDir = $check['is_dir_hint'] || $isDirByMode;
        $encrypted = ((int) ($stat['encryption_method'] ?? 0)) !== 0;
        $reason = $check['reason'];
        if ($isSymlink) {
            $reason = 'symbolic link entry';
        }
        $mtime = (int) ($stat['mtime'] ?? 0);
        return [
            'index' => $index,
            'name' => $name,
            'normalized_name' => $check['normalized'],
            'is_directory' => $isDir,
            'is_symlink' => $isSymlink,
            'encrypted' => $encrypted,
            'size' => (int) ($stat['size'] ?? 0),
            'compressed_size' => (int) ($stat['comp_size'] ?? $stat['csize'] ?? 0),
            'mtime' => TextFile::isoTime($mtime),
            'mtime_ms' => $mtime * 1000,
            'compression_method' => (int) ($stat['comp_method'] ?? $stat['compression_method'] ?? 0),
            'safe_path' => $check['safe'] && !$isSymlink,
            'unsafe_reason' => $reason,
        ];
    }

    /**
     * @return array{safe: bool, normalized: string, reason: ?string, is_dir_hint: bool}
     */
    private function checkEntryName(string $name): array
    {
        if ($name === '' || str_contains($name, "\0")) {
            return ['safe' => false, 'normalized' => '', 'reason' => 'empty or null-containing entry name', 'is_dir_hint' => false];
        }
        if (str_contains($name, '\\')) {
            return ['safe' => false, 'normalized' => '', 'reason' => 'backslash in entry name', 'is_dir_hint' => false];
        }
        $dirHint = str_ends_with($name, '/');
        $trimmed = rtrim($name, '/');
        if ($trimmed === '' || str_starts_with($trimmed, '/') || preg_match('~^[A-Za-z]:~', $trimmed) === 1) {
            return ['safe' => false, 'normalized' => '', 'reason' => 'absolute or empty archive path', 'is_dir_hint' => $dirHint];
        }
        foreach (explode('/', $trimmed) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return ['safe' => false, 'normalized' => '', 'reason' => 'path traversal or non-canonical segment', 'is_dir_hint' => $dirHint];
            }
        }
        return ['safe' => true, 'normalized' => $trimmed, 'reason' => null, 'is_dir_hint' => $dirHint];
    }

    /**
     * @return array{0: bool, 1: bool} [isSymlink, isDirectory]
     */
    private function externalType(ZipArchive $zip, int $index): array
    {
        if (!method_exists($zip, 'getExternalAttributesIndex') || !defined('ZipArchive::OPSYS_UNIX')) {
            return [false, false];
        }
        $opsys = 0;
        $attr = 0;
        if (!$zip->getExternalAttributesIndex($index, $opsys, $attr)) {
            return [false, false];
        }
        if ($opsys !== ZipArchive::OPSYS_UNIX) {
            return [false, false];
        }
        $mode = ($attr >> 16) & 0xFFFF;
        $type = $mode & 0170000;
        return [$type === 0120000, $type === 0040000];
    }

    private function ratioExceeded(int $size, int $compressed, int $maxRatio, int $minBytes): bool
    {
        if ($size <= 0 || $size < $minBytes) {
            return false;
        }
        if ($compressed <= 0) {
            return true;
        }
        return ($size / $compressed) > $maxRatio;
    }

    /**
     * @return array{archive_bytes: int, entry_count: int}
     */
    private function archiveSummary(ZipArchive $zip, string $archiveAbs): array
    {
        return ['archive_bytes' => (int) filesize($archiveAbs), 'entry_count' => $zip->numFiles];
    }
}
