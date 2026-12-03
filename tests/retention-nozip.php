<?php
declare(strict_types=1);

use Galaxy\Logging\JsonFileWriter;

if (extension_loaded('zip')) {
    throw new RuntimeException('Run with php -n to verify optional ZIP behavior.');
}
require dirname(__DIR__) . '/src/LogWriterInterface.php';
require dirname(__DIR__) . '/src/LogRetention.php';
require dirname(__DIR__) . '/src/JsonFileWriter.php';
$directory = $argv[1] . '/' . bin2hex(random_bytes(8));
mkdir($directory, 0700, true);
$file = $directory . '/2026-01-01.jsonl';
file_put_contents($file, 'retain');
$writer = new JsonFileWriter($directory);
$result = $writer->deleteBefore('2026-02-01', $directory . '/archive');
if ($result['deleted'] !== [] || count($result['errors']) !== 1 || file_get_contents($file) !== 'retain') {
    throw new RuntimeException('Archive failure without ext-zip deleted a source.');
}
$result = $writer->deleteBefore('2026-02-01');
if ($result['deleted'] !== ['2026-01-01.jsonl'] || $result['errors'] !== [] || file_exists($file)) {
    throw new RuntimeException('Plain cleanup unexpectedly requires ext-zip.');
}
echo 'PASS Log retention without ZIP: archive failure preserves source; plain cleanup works.', PHP_EOL;
