<?php
declare(strict_types=1);

namespace Galaxy\Logging;

use InvalidArgumentException;
use RuntimeException;

final class JsonFileWriter implements LogWriterInterface
{

    public function __construct(private readonly string $directory)
    {

        $path = str_replace('\\', '/', $directory);
        if ($path === '' || str_contains($path, "\0")
            || !(str_starts_with($path, '/') || preg_match('~\A[A-Za-z]:/~', $path))) {
            throw new InvalidArgumentException('Logging directory must be an absolute local path.');
        }

    }

    public function deleteBefore(string $date, ?string $archiveDirectory = null): array
    {
        return (new LogRetention($this->directory))->deleteBefore($date, $archiveDirectory);
    }

    public function write(array $record): void
    {

        $line = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        $directoryLock = LogRetention::lockDirectory($this->directory, LOCK_SH);
        $file = null;
        try {

            $path = $this->directory . '/' . gmdate('Y-m-d') . '.jsonl';
            LogRetention::assertPath($path);
            $file = @fopen($path, 'ab');
            if ($file === false || !flock($file, LOCK_EX)) {
                throw new RuntimeException('Cannot open or lock request log.');
            }

            $offset = 0;
            $length = strlen($line);
            while ($offset < $length) {
                $written = @fwrite($file, substr($line, $offset));
                if ($written === false || $written === 0) {
                    throw new RuntimeException('Cannot write request log.');
                }

                $offset += $written;
            }
            if (!@fflush($file)) {
                throw new RuntimeException('Cannot flush request log.');
            }

        } finally {

            if (is_resource($file)) {
                flock($file, LOCK_UN);
                fclose($file);
            }
            flock($directoryLock, LOCK_UN);
            fclose($directoryLock);

        }

    }

}
