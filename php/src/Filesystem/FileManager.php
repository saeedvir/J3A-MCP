<?php

declare(strict_types=1);

namespace Assistant\Filesystem;

use Assistant\Core\Config;
use Assistant\Exception\ConflictException;
use Assistant\Exception\NotFoundException;
use Assistant\Exception\ToolException;
use Assistant\Security\PathGuard;

/**
 * File metadata plus rename/move/copy/delete/chmod operations for files and directories.
 */
final class FileManager
{
    public function __construct(
        private readonly PathGuard $guard,
        private readonly Config $config,
    ) {
    }

    public function info(string $path, bool $includeSha256 = true): array
    {
        $abs = $this->guard->resolveExisting($path, true);
        if (!file_exists($abs)) {
            throw new NotFoundException(sprintf('Path not found: %s', $path));
        }
        clearstatcache(true, $abs);
        $isDir = is_dir($abs);
        $isFile = is_file($abs);
        $size = $isFile ? (int) filesize($abs) : 0;
        $perms = fileperms($abs);
        $perms = $perms === false ? 0 : $perms;

        $data = [
            'path' => $this->guard->relative($abs),
            'type' => $isDir ? 'directory' : ($isFile ? 'file' : 'other'),
            'size' => $size,
            'extension' => $isFile ? (strtolower(pathinfo($abs, PATHINFO_EXTENSION)) ?: null) : null,
            'mime_type' => $isDir ? 'inode/directory' : ($isFile ? TextFile::mimeType($abs, $this->looksBinary($abs)) : 'application/octet-stream'),
            'permissions' => sprintf('%04o', $perms & 0777),
            'readable' => is_readable($abs),
            'writable' => is_writable($abs),
            'executable' => is_executable($abs),
            'mtime' => TextFile::isoTime((int) filemtime($abs)),
            'mtime_ms' => ((int) filemtime($abs)) * 1000,
            'ctime' => TextFile::isoTime((int) filectime($abs)),
            'atime' => TextFile::isoTime((int) fileatime($abs)),
        ];

        if ($isFile) {
            $binary = $this->looksBinary($abs);
            $data['is_binary'] = $binary;
            $data['sha256'] = ($includeSha256 && $size <= (int) $this->config->get('limits.max_read_bytes'))
                ? (hash_file('sha256', $abs) ?: null)
                : null;
            if ($includeSha256 && $data['sha256'] === null) {
                $data['sha256_note'] = 'Omitted: file is larger than limits.max_read_bytes or unreadable.';
            }
        }
        return $data;
    }

    public function rename(string $path, string $destination, bool $overwrite = false, bool $createDirs = true): array
    {
        return $this->move($path, $destination, $overwrite, $createDirs);
    }

    public function move(string $source, string $destination, bool $overwrite = false, bool $createDirs = true): array
    {
        $srcAbs = $this->guard->resolveEntry($source, false);
        $dstAbs = $this->guard->resolveForWrite($destination, false);
        if ($srcAbs === $dstAbs) {
            throw new ConflictException('Source and destination are identical.');
        }
        $type = is_link($srcAbs) ? 'symlink' : (is_dir($srcAbs) ? 'directory' : 'file');
        if ($type === 'directory' && ($dstAbs === $srcAbs || str_starts_with($dstAbs, $srcAbs . '/'))) {
            throw new ToolException('Cannot move a directory into itself or one of its descendants.');
        }

        $dstParent = dirname($dstAbs);
        if (!is_dir($dstParent)) {
            if (!$createDirs) {
                throw new NotFoundException('Destination parent directory does not exist (set create_dirs=true to create it).');
            }
            if (!@mkdir($dstParent, 0755, true) && !is_dir($dstParent)) {
                throw new ToolException('Unable to create destination parent directory.');
            }
        }

        $dstExists = file_exists($dstAbs);
        if ($dstExists) {
            if (!$overwrite) {
                throw new ConflictException(sprintf('Destination already exists: %s', $this->guard->relative($dstAbs)));
            }
            if (is_dir($dstAbs)) {
                if ($type !== 'directory') {
                    throw new ToolException('Cannot overwrite a directory with a file or symlink.');
                }
                if (!DirectoryScanner::isEmptyDirectory($dstAbs)) {
                    throw new ConflictException('Cannot overwrite a non-empty destination directory.');
                }
                if (!@rmdir($dstAbs)) {
                    throw new ToolException('Unable to replace empty destination directory.');
                }
            } elseif ($type === 'directory') {
                throw new ToolException('Cannot overwrite a file with a directory.');
            }
        }

        $renamed = @rename($srcAbs, $dstAbs);
        if (!$renamed && $dstExists && is_file($dstAbs)) {
            // Some platforms (notably Windows) refuse rename-over-existing-file.
            if (@unlink($dstAbs)) {
                $renamed = @rename($srcAbs, $dstAbs);
            }
        }
        if (!$renamed) {
            throw new ToolException(sprintf('Unable to move %s to the destination.', $this->guard->relative($srcAbs)));
        }
        clearstatcache(true, $dstAbs);
        return [
            'from' => $this->guard->relative($srcAbs),
            'to' => $this->guard->relative($dstAbs),
            'type' => $type,
            'overwritten' => $dstExists,
        ];
    }

    public function copy(string $source, string $destination, bool $overwrite = false, bool $recursive = true, bool $createDirs = true): array
    {
        $srcAbs = $this->guard->resolveExisting($source, false);
        $dstAbs = $this->guard->resolveForWrite($destination, false);
        if ($srcAbs === $dstAbs) {
            throw new ConflictException('Source and destination are identical.');
        }
        $srcRel = $this->guard->relative($srcAbs);
        $dstRel = $this->guard->relative($dstAbs);

        if (is_dir($srcAbs)) {
            if (!$recursive) {
                throw new ToolException('Source is a directory; set recursive=true to copy it.');
            }
            if ($dstAbs === $srcAbs || str_starts_with($dstAbs, $srcAbs . '/')) {
                throw new ToolException('Cannot copy a directory into itself or one of its descendants.');
            }
            if (file_exists($dstAbs)) {
                throw new ConflictException(sprintf('Destination already exists: %s', $dstRel));
            }
            $this->ensureParent($dstAbs, $createDirs);
            if (!@mkdir($dstAbs, 0755)) {
                throw new ToolException('Unable to create destination directory.');
            }
            $stats = ['files' => 0, 'directories' => 0, 'bytes' => 0];
            try {
                $this->copyDirectory($srcAbs, $dstAbs, $stats);
            } catch (\Throwable $e) {
                $this->removeTreeQuietly($dstAbs);
                throw $e;
            }
            return [
                'from' => $srcRel,
                'to' => $dstRel,
                'type' => 'directory',
                'overwritten' => false,
                'files_copied' => $stats['files'],
                'directories_created' => $stats['directories'] + 1,
                'bytes_copied' => $stats['bytes'],
            ];
        }

        if (!is_file($srcAbs)) {
            throw new ToolException('Source is not a regular file or directory.');
        }
        $dstExisted = file_exists($dstAbs);
        if ($dstExisted) {
            if (is_dir($dstAbs)) {
                throw new ToolException('Destination is a directory.');
            }
            if (!$overwrite) {
                throw new ConflictException(sprintf('Destination already exists: %s (set overwrite=true to replace it).', $dstRel));
            }
        }
        $this->ensureParent($dstAbs, $createDirs);
        $bytes = $this->copyFileAtomic($srcAbs, $dstAbs);
        return [
            'from' => $srcRel,
            'to' => $dstRel,
            'type' => 'file',
            'overwritten' => $dstExisted,
            'bytes_copied' => $bytes,
            'sha256' => hash_file('sha256', $dstAbs) ?: null,
        ];
    }

    public function deleteFile(string $path): array
    {
        $abs = $this->guard->resolveEntry($path, false);
        $relative = $this->guard->relative($abs);
        $isLink = is_link($abs);
        if (is_dir($abs) && !$isLink) {
            throw new ToolException(sprintf('Path is a directory, not a file: %s (use delete_directory).', $relative));
        }
        if (!file_exists($abs) && !$isLink) {
            throw new NotFoundException(sprintf('Path not found: %s', $relative));
        }
        if (!@unlink($abs)) {
            throw new ToolException(sprintf('Unable to delete: %s', $relative));
        }
        return ['path' => $relative, 'deleted' => true, 'type' => $isLink ? 'symlink' : 'file'];
    }

    public function setPermissions(string $path, string $mode, bool $recursive = false): array
    {
        if (preg_match('/^0?[0-7]{3}$/', $mode) !== 1) {
            throw new ToolException('mode must be an octal permission such as "0644" or "755" (special bits are not allowed).');
        }
        $modeInt = intval($mode, 8);
        if ($modeInt < 0 || $modeInt > 0777) {
            throw new ToolException('mode must be between 0000 and 0777.');
        }
        $normalizedMode = sprintf('%04o', $modeInt);
        $abs = $this->guard->resolveEntry($path, false);
        $relative = $this->guard->relative($abs);
        if (is_link($abs)) {
            throw new ToolException('Refusing to change permissions of a symbolic link.');
        }
        if (!file_exists($abs)) {
            throw new NotFoundException(sprintf('Path not found: %s', $relative));
        }

        $changed = 0;
        $skipped = 0;
        $apply = function (string $targetAbs, string $targetRel) use (&$apply, &$changed, &$skipped, $modeInt, $recursive): void {
            if (is_link($targetAbs)) {
                $skipped++;
                return;
            }
            if ($this->guard->isProtected($targetAbs) || $this->guard->isDeniedRelative($targetRel)) {
                $skipped++;
                return;
            }
            if (!@chmod($targetAbs, $modeInt)) {
                throw new ToolException(sprintf('Unable to change permissions: %s', $targetRel));
            }
            $changed++;
            if ($recursive && is_dir($targetAbs)) {
                $names = @scandir($targetAbs);
                if ($names === false) {
                    throw new ToolException(sprintf('Unable to read directory: %s', $targetRel));
                }
                foreach ($names as $name) {
                    if ($name === '.' || $name === '..') {
                        continue;
                    }
                    $apply($targetAbs . '/' . $name, $targetRel === '.' ? $name : $targetRel . '/' . $name);
                }
            }
        };
        $apply($abs, $relative);

        return [
            'path' => $relative,
            'mode' => $normalizedMode,
            'recursive' => $recursive,
            'changed' => $changed,
            'skipped' => $skipped,
        ];
    }

    private function ensureParent(string $abs, bool $createDirs): void
    {
        $parent = dirname($abs);
        if (is_dir($parent)) {
            return;
        }
        if (!$createDirs) {
            throw new NotFoundException('Destination parent directory does not exist (set create_dirs=true to create it).');
        }
        if (!@mkdir($parent, 0755, true) && !is_dir($parent)) {
            throw new ToolException('Unable to create destination parent directory.');
        }
    }

    /**
     * @param array{files: int, directories: int, bytes: int} $stats
     */
    private function copyDirectory(string $srcAbs, string $dstAbs, array &$stats): void
    {
        $names = @scandir($srcAbs);
        if ($names === false) {
            throw new ToolException('Unable to read source directory.');
        }
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $childSrc = $srcAbs . '/' . $name;
            $childDst = $dstAbs . '/' . $name;
            $childRel = $this->guard->relative($childSrc);
            if ($this->guard->isProtected($childSrc) || $this->guard->isDeniedRelative($childRel)) {
                throw new ToolException(sprintf('Refusing to copy protected or denied path: %s', $childRel));
            }
            if (is_link($childSrc)) {
                throw new ToolException(sprintf('Symbolic links are not copied: %s', $childRel));
            }
            if (is_dir($childSrc)) {
                if (!@mkdir($childDst, 0755)) {
                    throw new ToolException('Unable to create directory while copying.');
                }
                $stats['directories']++;
                $this->copyDirectory($childSrc, $childDst, $stats);
            } elseif (is_file($childSrc)) {
                $stats['bytes'] += $this->copyFileAtomic($childSrc, $childDst);
                $stats['files']++;
            }
        }
    }

    private function copyFileAtomic(string $srcAbs, string $dstAbs): int
    {
        $in = @fopen($srcAbs, 'rb');
        if ($in === false) {
            throw new ToolException('Unable to open source file.');
        }
        $dir = dirname($dstAbs);
        $tmp = $dir . '/.' . basename($dstAbs) . '.tmp.' . bin2hex(random_bytes(8));
        $out = @fopen($tmp, 'xb');
        if ($out === false) {
            fclose($in);
            throw new ToolException('Unable to create temporary file for copy.');
        }
        $bytes = 0;
        try {
            $copied = stream_copy_to_stream($in, $out);
            if ($copied === false) {
                throw new ToolException('Unable to copy file contents.');
            }
            $bytes = $copied;
            $mode = fileperms($srcAbs);
            @chmod($tmp, ($mode === false ? 0644 : ($mode & 0777)) ?: 0644);
        } catch (\Throwable $e) {
            fclose($in);
            fclose($out);
            @unlink($tmp);
            throw $e;
        }
        fclose($in);
        fclose($out);
        if (!@rename($tmp, $dstAbs)) {
            if (file_exists($dstAbs) && is_file($dstAbs) && @unlink($dstAbs)) {
                if (@rename($tmp, $dstAbs)) {
                    clearstatcache(true, $dstAbs);
                    return $bytes;
                }
            }
            @unlink($tmp);
            throw new ToolException('Unable to finalize copied file.');
        }
        clearstatcache(true, $dstAbs);
        return $bytes;
    }

    private function removeTreeQuietly(string $abs): void
    {
        if (is_link($abs) || is_file($abs)) {
            @unlink($abs);
            return;
        }
        if (!is_dir($abs)) {
            return;
        }
        foreach (@scandir($abs) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $child = $abs . '/' . $name;
            if (is_link($child) || is_file($child)) {
                @unlink($child);
            } elseif (is_dir($child)) {
                $this->removeTreeQuietly($child);
            }
        }
        @rmdir($abs);
    }

    private function looksBinary(string $abs): bool
    {
        $handle = @fopen($abs, 'rb');
        if ($handle === false) {
            return true;
        }
        $sample = (string) fread($handle, 8192);
        fclose($handle);
        return TextFile::isBinarySample($sample);
    }
}
