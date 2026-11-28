<?php
declare(strict_types=1);

namespace Galaxy\Logging;

interface LogWriterInterface
{
    public function write(array $record): void;
}
