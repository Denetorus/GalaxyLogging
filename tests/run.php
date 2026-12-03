<?php
declare(strict_types=1);

$autoload = $argv[1] ?? dirname(__DIR__) . '/vendor/autoload.php';
$loader = require $autoload;
if (!in_array('--installed', $argv, true)) {
    $loader->addPsr4('Galaxy\\Logging\\', dirname(__DIR__) . '/src', true);
}

use Galaxy\Logging\GLogger;
use Galaxy\Logging\JsonFileWriter;
use Galaxy\Logging\LogWriterInterface;
use Galaxy\Result\GResult;

if (($argv[2] ?? null) === '--worker') {
    $writer = new JsonFileWriter($argv[3]);
    for ($index = 0; $index < 30; $index++) {
        $writer->write(['worker' => $argv[4], 'index' => $index]);
    }
    exit(0);
}

$checks = 0;
$assert = static function (bool $condition) use (&$checks): void {
    $checks++;
    if (!$condition) {
        throw new RuntimeException('Logging check failed: ' . $checks);
    }
};

final class MemoryWriter implements LogWriterInterface
{

    public array $records = [];
    public bool $fail = false;

    public function write(array $record): void
    {
        if ($this->fail) {
            throw new RuntimeException('secret writer diagnostic');
        }
        $this->records[] = $record;
    }

}

$writer = new MemoryWriter();
$id = '861b307b-31b6-4381-8036-c0d1fa3a48c7';

$parameters = ['query' => ['from' => 1, 'token' => 'explicit-secret', 'tags' => ['a', 'b']],
    'json' => ['nested' => ['token' => 'nested-secret', 'to' => 2]]];
foreach ([
    [[], $parameters],
    [['includeParameters' => []], []],
    [['excludeParameters' => []], $parameters],
    [['includeParameters' => ['from', 'to']], ['query' => ['from' => 1], 'json' => ['nested' => ['to' => 2]]]],
    [['excludeParameters' => ['token']], ['query' => ['from' => 1, 'tags' => ['a', 'b']],
        'json' => ['nested' => ['to' => 2]]]],
] as [$selection, $expected]) {
    $writer->records = [];
    $logger = new GLogger($writer, $id, 'Test', 'http', [], ['startLevel' => 'detailed', ...$selection], $parameters);
    $logger->start();
    $assert($writer->records[0]['parameters'] === $expected);
}

$result = (new GResult())->setData('answer', 42);
$result->addError(1001, 'Error detail', ['field' => 'from'], consoleCode: 4);
$result->addWarning(1002, 'Warning detail');
foreach ([null, [], ['data'], ['errors'], ['warnings'], ['errors', 'warnings', 'data']] as $fields) {

    $writer->records = [];
    $config = ['finishLevel' => 'detailed'];
    if ($fields !== null) {
        $config['finishFields'] = $fields;
    }

    $logger = new GLogger($writer, $id, 'Test', 'http', [], $config);
    $logger->finish($result);
    $details = $writer->records[0]['details'];
    $assert(array_keys($details) === ($fields ?? ['errors', 'warnings']));
    foreach ($details as $field => $value) {
        $assert($value === match ($field) {
            'errors' => array_values($result->getErrors()),
            'warnings' => array_values($result->getWarnings()),
            'data' => $result->getAllData(),
        });
    }

}
foreach ([['startLevel' => 'verbose'], ['finishLevel' => false], ['finishFields' => ['unknown']],
    ['includeParameters' => [], 'excludeParameters' => []], ['includeParameters' => 'from']] as $config) {

    try {
        new GLogger($writer, $id, 'Test', 'http', [], $config);
        throw new LogicException('Invalid logging selection accepted.');
    } catch (InvalidArgumentException) {
        $assert(true);
    }

}
$directory = $argv[2] ?? throw new RuntimeException('Provide an isolated verification directory.');
$directory .= '/' . bin2hex(random_bytes(16));
$fileWriter = new JsonFileWriter($directory);
$fileWriter->write(['value' => "one\ntwo", 'unicode' => 'Журнал']);
$file = $directory . '/' . gmdate('Y-m-d') . '.jsonl';
$lines = file($file, FILE_IGNORE_NEW_LINES);
$assert(count($lines) === 1);
$assert(json_decode($lines[0], true, flags: JSON_THROW_ON_ERROR)['value'] === "one\ntwo");
try {
    $fileWriter->write(['value' => "\xff"]);
    throw new LogicException('Invalid JSON accepted.');
} catch (JsonException) {
    $assert(count(file($file)) === 1);
}

$logger = new GLogger($fileWriter, $id, 'Filesystem test', 'http');
$logger->start();
$logger->finish(new GResult());
$assert(count(file($file)) === 3);
try {
    (new JsonFileWriter($file))->write(['test' => true]);
    throw new LogicException('Expected a blocked writer.');
} catch (RuntimeException $error) {
    $assert(!str_contains($error->getMessage(), $directory));
}
try {
    new JsonFileWriter('relative/path');
    throw new LogicException('Relative logging directory accepted.');
} catch (InvalidArgumentException) {
    $assert(true);
}

$parallel = $directory . '/parallel';
$workers = [];
for ($index = 0; $index < 3; $index++) {
    $workers[] = proc_open([PHP_BINARY, __FILE__, $autoload, '--worker', $parallel, (string) $index,
        ...(in_array('--installed', $argv, true) ? ['--installed'] : [])], [], $pipes);
}
foreach ($workers as $worker) {
    $assert(is_resource($worker) && proc_close($worker) === 0);
}

$records = file($parallel . '/' . gmdate('Y-m-d') . '.jsonl', FILE_IGNORE_NEW_LINES);
$assert(count($records) === 90);
$seen = [];
foreach ($records as $line) {
    $record = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    $seen[$record['worker'] . ':' . $record['index']] = true;
}

$assert(count($seen) === 90);
echo 'PASS GalaxyLogging: ', $checks, ' checks; no public network.', PHP_EOL;
