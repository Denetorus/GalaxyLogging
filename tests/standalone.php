<?php
declare(strict_types=1);

use Galaxy\Logging\GLogger;
use Galaxy\Logging\JsonFileWriter;
use Galaxy\Logging\LogWriterInterface;
use Galaxy\Result\GResult;

$autoload = $argv[1] ?? dirname(__DIR__) . '/vendor/autoload.php';
require $autoload;
$base = $argv[2] ?? sys_get_temp_dir();
$directory = $base . '/galaxy-logging-' . bin2hex(random_bytes(8));
$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    ++$checks;
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$assert(!class_exists('Galaxy\\Application\\GApp'), 'Standalone test must not install GalaxyApplication.');
$assert(!interface_exists('Galaxy\\Application\\ApplicationStageInterface'), 'Stage dependency unexpectedly installed.');

final class StandaloneMemoryWriter implements LogWriterInterface
{

    public array $records = [];

    public function write(array $record): void
    {
        $this->records[] = $record;
    }

}

$requestId = '861b307b-31b6-4381-8036-c0d1fa3a48c7';
$writer = new StandaloneMemoryWriter();
$logger = new GLogger($writer, $requestId, 'Example', 'cli', ['command' => 'example']);
$result = new GResult(name: 'Example');
$result->addWarning(1001, 'A warning.');
$result->addError(1002, 'An error.', consoleCode: 3);
$logger->start();
$logger->start();
$logger->finish($result);
$logger->finish($result);
$assert(count($writer->records) === 2, 'Start and finish must be idempotent.');
[$start, $finish] = $writer->records;
$assert($start['event'] === 'start' && $finish['event'] === 'finish', 'Incorrect event order.');
$assert($start['requestId'] === $requestId && $finish['requestId'] === $requestId, 'Request correlation differs.');
$assert($start['application'] === 'Example' && $start['channel'] === 'cli', 'Metadata differs.');
$assert($start['request'] === ['command' => 'example'], 'Trusted request descriptor lost.');
$assert(!isset($start['parameters']) && !isset($finish['details']), 'Basic level exposed details.');
$assert($finish['code'] === 1002 && $finish['consoleCode'] === 3 && !$finish['success'], 'Result codes differ.');
$assert(array_key_exists('code', $finish) && !array_key_exists('businessCode', $finish)
    && $finish['code'] === $result->getBusinessCode(), 'JSON code key must retain the business code.');
$assert($finish['errors'] === 1 && $finish['warnings'] === 1 && $finish['messages'] === 0, 'Counts differ.');
$assert($finish['durationMs'] >= 0 && $finish['stageFailures'] === [], 'Finish metadata differs.');

foreach ([[], ['includeParameters' => ['name']], ['excludeParameters' => ['token']]] as $selection) {

    $writer = new StandaloneMemoryWriter();
    $logger = new GLogger($writer, $requestId, 'Example', 'http', [],
        ['startLevel' => 'detailed', 'finishLevel' => 'detailed'] + $selection,
        ['name' => 'demo', 'token' => 'fixture-token']);
    $logger->start();
    $logger->finish($result);
    $expected = $selection === [] ? ['name' => 'demo', 'token' => 'fixture-token'] : ['name' => 'demo'];
    $assert($writer->records[0]['parameters'] === $expected, 'Parameter selection differs.');
    $assert(count($writer->records[1]['details']['errors']) === 1, 'Detailed errors missing.');
    $assert(count($writer->records[1]['details']['warnings']) === 1, 'Detailed warnings missing.');
    $assert(!isset($writer->records[1]['details']['data']), 'Data must be explicitly selected.');

}
$writer = new StandaloneMemoryWriter();
$result->setData('processed', 2);
$logger = new GLogger($writer, $requestId, 'Example', 'cli', [],
    ['finishLevel' => 'detailed', 'finishFields' => ['data']]);
$logger->finish($result);
$assert($writer->records[0]['details'] === ['data' => ['processed' => 2]], 'Finish section selection differs.');
foreach ([['startLevel' => 'unknown'], ['includeParameters' => [], 'excludeParameters' => []]] as $config) {
    try {
        new GLogger($writer, $requestId, 'Example', 'cli', [], $config);
        throw new RuntimeException('Invalid configuration accepted.');
    } catch (InvalidArgumentException) {
        $assert(true, 'Invalid configuration rejected.');
    }
}

$fileWriter = new JsonFileWriter($directory);
$logger = new GLogger($fileWriter, $requestId, 'Example', 'cli');
$logger->start();
$logger->finish(new GResult());
$lines = file($directory . '/' . gmdate('Y-m-d') . '.jsonl', FILE_IGNORE_NEW_LINES);
$assert(count($lines) === 2, 'Expected two complete JSON lines.');
foreach ($lines as $line) {
    $record = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    $assert($record['requestId'] === $requestId, 'File correlation differs.');
}
$assert($fileWriter->deleteBefore('2000-01-01') === ['archive' => null, 'deleted' => [], 'errors' => []],
    'Empty retention selection differs.');
$assert(is_file($directory . '/' . gmdate('Y-m-d') . '.jsonl'), 'Current log deleted.');
$assert(!class_exists('Galaxy\\Application\\GApp', false), 'Standalone flow loaded GalaxyApplication.');
foreach (['Galaxy\\Logging\\Stages\\StartStage', 'Galaxy\\Logging\\Stages\\FinishStage'] as $stage) {
    try {
        class_exists($stage);
        throw new RuntimeException('A Stage loaded without its required integration dependency.');
    } catch (Error $error) {
        $assert(str_contains($error->getMessage(), 'ApplicationStageInterface'), 'Unexpected optional-dependency failure.');
    }
}
echo 'PASS standalone: ', $checks, ' checks; GalaxyResult only, no GalaxyApplication.', PHP_EOL;
