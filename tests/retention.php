<?php
declare(strict_types=1);

$loader = require $argv[1];
if (($argv[3] ?? '') !== '--installed') {
    $loader->addPsr4('Galaxy\\Logging\\', dirname(__DIR__) . '/src', true);
}

use Galaxy\Logging\JsonFileWriter;

$checks = 0;
$assert = static function (bool $ok) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException('Retention check failed: ' . ($checks + 1));
    }
    $checks++;
};
$base = $argv[2] . '/' . bin2hex(random_bytes(8));
$make = static function (string $suffix) use ($base): string {
    $path = $base . '/' . $suffix;
    mkdir($path, 0700, true);
    return $path;
};
$logs = $make('logs');
$content = ['2026-01-01.jsonl' => "first\n", '2026-01-15.jsonl' => '', '2026-01-31.jsonl' => "last\n"];
foreach ($content as $name => $text) {
    file_put_contents($logs . '/' . $name, $text);
}
foreach (['2026-02-01.jsonl', '2026-02-30.jsonl', 'notes.txt', 'prefix-2026-01-01.jsonl'] as $name) {
    file_put_contents($logs . '/' . $name, 'keep');
}
mkdir($logs . '/nested');
file_put_contents($logs . '/nested/2026-01-01.jsonl', 'keep');
file_put_contents($logs . '/' . gmdate('Y-m-d') . '.jsonl', 'today');
$writer = new JsonFileWriter($logs);
$r = $writer->deleteBefore('2026-02-01', $base . '/archives');
$assert($r['errors'] === [] && $r['deleted'] === array_keys($content));
$assert((bool) preg_match('/logs_2026-01-01_2026-01-31_\d{8}T\d{6}Z_[a-f0-9]{16}\.zip\z/', $r['archive']));
$zip = new ZipArchive();
$assert($zip->open($r['archive'], ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true);
$manifest = json_decode($zip->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
$assert($manifest['period'] === ['from' => '2026-01-01', 'to' => '2026-01-31']);
$assert($zip->numFiles === 4);
foreach ($content as $name => $text) {
    $assert(!file_exists($logs . '/' . $name));
    $assert($zip->getFromName($name) === $text);
    $assert($manifest['files'][$name] === ['size' => strlen($text), 'sha256' => hash('sha256', $text)]);
}
$zip->close();
$assert(file_get_contents($logs . '/2026-02-01.jsonl') === 'keep');
$assert(is_file($logs . '/2026-02-30.jsonl') && is_file($logs . '/notes.txt'));
$assert(file_get_contents($logs . '/nested/2026-01-01.jsonl') === 'keep');
$empty = $writer->deleteBefore('2026-02-01', $base . '/unused');
$assert($empty === ['archive' => null, 'deleted' => [], 'errors' => []] && !file_exists($base . '/unused'));
$archiveHash = hash_file('sha256', $r['archive']);
file_put_contents($logs . '/2026-01-01.jsonl', "again\n");
$second = $writer->deleteBefore('2026-02-01', $base . '/archives');
$assert($second['archive'] !== $r['archive'] && hash_file('sha256', $r['archive']) === $archiveHash);
file_put_contents($logs . '/2026-01-01.jsonl', 'plain');
$plain = $writer->deleteBefore('2026-02-01');
$assert($plain['archive'] === null && $plain['deleted'] === ['2026-01-01.jsonl'] && $plain['errors'] === []);
foreach (['2026-02-30', '2026-2-01', '2026-01-01 ', '0000-01-01', '../2026-01-01'] as $bad) {

    try {
        $writer->deleteBefore($bad);
        throw new RuntimeException('Invalid cutoff accepted.');
    } catch (InvalidArgumentException) {
        $assert(true);
    }

}
file_put_contents($logs . '/9999-01-01.jsonl', 'future');
$writer->deleteBefore('9999-12-31');
$assert(file_get_contents($logs . '/9999-01-01.jsonl') === 'future');
$assert(file_get_contents($logs . '/' . gmdate('Y-m-d') . '.jsonl') === 'today');
$failed = $make('failed');
file_put_contents($failed . '/2026-01-01.jsonl', 'retain');
file_put_contents($base . '/not-a-directory', 'block');
$failure = (new JsonFileWriter($failed))->deleteBefore('2026-02-01', $base . '/not-a-directory');
$assert($failure['deleted'] === [] && count($failure['errors']) === 1);
$assert(file_get_contents($failed . '/2026-01-01.jsonl') === 'retain');
$failure = (new JsonFileWriter($failed))->deleteBefore('2026-02-01', $base . '/../escape');
$assert($failure['deleted'] === [] && count($failure['errors']) === 1);
$lock = fopen($failed . '/.galaxy-logging.lock', 'c+b');
flock($lock, LOCK_SH);
$failure = (new JsonFileWriter($failed))->deleteBefore('2026-02-01', $base . '/busy');
$assert($failure['deleted'] === [] && count($failure['errors']) === 1 && !file_exists($base . '/busy'));
fclose($lock);
$busy = fopen($failed . '/2026-01-01.jsonl', 'rb');
flock($busy, LOCK_EX);
$failure = (new JsonFileWriter($failed))->deleteBefore('2026-02-01', $base . '/busy-file');
$assert($failure['deleted'] === [] && count($failure['errors']) === 1);
fclose($busy);
$link = $failed . '/2026-01-02.jsonl';
if (@symlink($logs . '/' . gmdate('Y-m-d') . '.jsonl', $link)) {
    $retained = (new JsonFileWriter($failed))->deleteBefore('2026-02-01');
    $assert(is_link($link) && file_get_contents($logs . '/' . gmdate('Y-m-d') . '.jsonl') === 'today');
} else {
    echo 'SKIP file symlink creation unavailable.', PHP_EOL;
}

$missing = (new JsonFileWriter($base . '/absent'))->deleteBefore('2026-02-01', $base . '/unused');
$assert($missing === ['archive' => null, 'deleted' => [], 'errors' => []]);
(new JsonFileWriter($failed))->write(['afterMaintenance' => true]);
$assert(is_file($failed . '/' . gmdate('Y-m-d') . '.jsonl'));
$corruptPath = $base . '/corrupt.zip';
copy($r['archive'], $corruptPath);
$corrupt = new ZipArchive();
$corrupt->open($corruptPath);
$corrupt->addFromString('2026-01-01.jsonl', "other\n");
$corrupt->close();
$verify = new ReflectionMethod(\Galaxy\Logging\LogRetention::class, 'verifyArchive');
try {
    $verify->invoke(new \Galaxy\Logging\LogRetention($logs), $corruptPath, $manifest['files'], $manifest);
    throw new LogicException('Corrupted archive accepted.');
} catch (RuntimeException) {
    $assert(true);
}

foreach (['//server/share/logs', '\\\\server\share\logs', '\\\\?\C:\logs', '\\\\.\C:\logs', 'C:logs'] as $unsafe) {
    try {
        \Galaxy\Logging\LogRetention::assertPath($unsafe);
        throw new LogicException('Nonlocal or drive-relative path accepted.');
    } catch (InvalidArgumentException) {
        $assert(true);
    }
}
echo 'PASS Log retention: ', $checks, ' checks.', PHP_EOL;
