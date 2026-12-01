<?php
declare(strict_types=1);

namespace Galaxy\Logging;

use InvalidArgumentException;
use RuntimeException;
use Throwable;
use ZipArchive;

/** @internal Filesystem implementation behind JsonFileWriter::deleteBefore(). */
final class LogRetention
{

    public function __construct(private readonly string $directory)
    {
    }

    public static function assertPath(string $path): void
    {

        $normalized = str_replace('\\', '/', $path);
        if ($path === '' || str_contains($path, "\0") || str_contains($path, '://')
            || str_starts_with($normalized, '//')
            || (DIRECTORY_SEPARATOR === chr(92) && !preg_match('~\A[A-Za-z]:/~', $normalized))
            || !(preg_match('~\A[A-Za-z]:/~', $normalized) || str_starts_with($normalized, '/'))
            || in_array('..', explode('/', $normalized), true)) {
            throw new InvalidArgumentException('An absolute local path without traversal is required.');
        }

        $current = rtrim($path, '/\\');
        while ($current !== '' && dirname($current) !== $current) {
            clearstatcache(true, $current);
            if (is_link($current)) {
                throw new RuntimeException('Log maintenance does not follow links.');
            }
            $current = dirname($current);
        }

    }

    public static function lockDirectory(string $directory, int $mode): mixed
    {

        self::assertPath($directory);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create logging directory.');
        }

        $path = $directory . '/.galaxy-logging.lock';
        self::assertPath($path);
        $lock = @fopen($path, 'c+b');
        if ($lock === false) {
            throw new RuntimeException('Cannot open logging maintenance lock.');
        }
        if (!flock($lock, $mode)) {
            fclose($lock);
            throw new RuntimeException('Logging directory is busy.');
        }
        return $lock;

    }

    public function deleteBefore(string $date, ?string $archiveDirectory = null): array
    {

        if (!self::validDate($date)) {
            throw new InvalidArgumentException('Cutoff must be a valid date in Y-m-d format.');
        }

        $result = ['archive' => null, 'deleted' => [], 'errors' => []];
        $lock = null;
        $handles = [];
        $operation = 'prepare';
        try {

            self::assertPath($this->directory);
            if ($archiveDirectory !== null) {
                self::assertPath($archiveDirectory);
            }

            if (!file_exists($this->directory)) {
                return $result;
            }

            $lock = self::lockDirectory($this->directory, LOCK_EX | LOCK_NB);
            $names = @scandir($this->directory);
            if ($names === false) {
                throw new RuntimeException('Cannot read logging directory.');
            }

            $files = [];
            foreach ($names as $name) {

                if (!preg_match('/\A(\d{4}-\d{2}-\d{2})\.jsonl\z/D', $name, $match)
                    || !self::validDate($match[1]) || $match[1] >= $date || $match[1] >= gmdate('Y-m-d')) {
                    continue;
                }

                $path = $this->directory . '/' . $name;
                if (is_link($path) || !is_file($path)) {
                    continue;
                }
                self::assertPath($path);
                $handle = @fopen($path, 'rb');
                if ($handle === false) {
                    throw new RuntimeException('Cannot read candidate log.');
                }

                $handles[] = $handle;
                if (!flock($handle, LOCK_SH | LOCK_NB)) {
                    throw new RuntimeException('Candidate log is busy.');
                }

                $stat = fstat($handle);
                $hash = hash_init('sha256');
                $bytes = hash_update_stream($hash, $handle);
                if ($stat === false || $bytes !== $stat['size']) {
                    throw new RuntimeException('Cannot snapshot candidate log.');
                }

                $files[$name] = ['size' => $bytes, 'sha256' => hash_final($hash)];

            }
            if ($files === []) {
                return $result;
            }
            ksort($files);
            if ($archiveDirectory !== null) {
                $operation = 'archive';
                $result['archive'] = $this->archive($files, $archiveDirectory);
            }
            $operation = 'verifySources';
            foreach ($files as $name => $metadata) {

                $path = $this->directory . '/' . $name;
                self::assertPath($path);
                clearstatcache(true, $path);
                if (!is_file($path) || @filesize($path) !== $metadata['size']
                    || @hash_file('sha256', $path) !== $metadata['sha256']) {
                    throw new RuntimeException('Source changed during log maintenance.');
                }

            }

            foreach ($handles as $handle) {
                fclose($handle);
            }
            $handles = [];
            foreach ($files as $name => $metadata) {

                try {
                    $removed = @unlink($this->directory . '/' . $name);
                } catch (Throwable) {
                    $removed = false;
                }
                if ($removed) {
                    $result['deleted'][] = $name;
                } else {
                    $result['errors'][] = ['file' => $name, 'operation' => 'delete', 'message' => 'Cannot delete log file.'];
                }

            }

        } catch (Throwable) {
            $result['errors'][] = ['file' => null, 'operation' => $operation,
                'message' => 'Log cleanup preparation failed; source files were retained.'];
        } finally {

            foreach ($handles as $handle) {
                fclose($handle);
            }

            if (is_resource($lock)) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }

        }
        return $result;

    }

    private static function validDate(string $date): bool
    {
        return preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D', $date, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    private function archive(array $files, string $directory): string
    {

        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('ZIP archiving requires ext-zip.');
        }

        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create archive directory.');
        }
        self::assertPath($directory);
        $names = array_keys($files);
        $first = substr($names[0], 0, 10);
        $last = substr($names[count($names) - 1], 0, 10);
        $path = $directory . '/logs_' . $first . '_' . $last . '_' . gmdate('Ymd\THis\Z')
            . '_' . bin2hex(random_bytes(8)) . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new RuntimeException('Cannot create archive.');
        }

        try {

            foreach ($files as $name => $metadata) {
                if (!$zip->addFile($this->directory . '/' . $name, $name)) {
                    throw new RuntimeException('Cannot add log to archive.');
                }
            }

            $manifest = ['version' => 1, 'createdAt' => gmdate('Y-m-d\TH:i:s\Z'),
                'period' => ['from' => $first, 'to' => $last], 'files' => $files];
            if (!$zip->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR))) {
                throw new RuntimeException('Cannot add archive manifest.');
            }

        } finally {
            $closed = @$zip->close();
        }
        if (!$closed) {
            throw new RuntimeException('Cannot close archive.');
        }

        $this->verifyArchive($path, $files, $manifest);
        return $path;

    }

    private function verifyArchive(string $path, array $files, array $manifest): void
    {

        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException('Cannot reopen archive.');
        }

        try {

            if ($zip->numFiles !== count($files) + 1
                || json_decode($zip->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR) !== $manifest) {
                throw new RuntimeException('Archive manifest mismatch.');
            }
            foreach ($files as $name => $metadata) {

                $stream = $zip->getStream($name);
                if ($stream === false) {
                    throw new RuntimeException('Archive entry missing.');
                }

                try {
                    $hash = hash_init('sha256');
                    $bytes = hash_update_stream($hash, $stream);
                    if ($bytes !== $metadata['size'] || hash_final($hash) !== $metadata['sha256']) {
                        throw new RuntimeException('Archive entry mismatch.');
                    }
                } finally {
                    fclose($stream);
                }

            }

        } finally {
            $zip->close();
        }

    }

}
