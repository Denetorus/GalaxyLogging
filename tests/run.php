<?php
declare(strict_types=1);

$autoload = $argv[1] ?? dirname(__DIR__) . '/vendor/autoload.php';
$loader = require $autoload;
if (!in_array('--installed', $argv, true)) {
    $loader->addPsr4('Galaxy\\Logging\\', dirname(__DIR__) . '/src', true);
}

use Galaxy\Application\ApplicationStageInterface;
use Galaxy\Application\GApp;
use Galaxy\Application\PresentationStage;
use Galaxy\Application\PresenterInterface;
use Galaxy\Logging\GLogger;
use Galaxy\Logging\JsonFileWriter;
use Galaxy\Logging\LogWriterInterface;
use Galaxy\Logging\Stages\FinishStage;
use Galaxy\Logging\Stages\StartStage;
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

final class ProbeStage implements ApplicationStageInterface
{

    public function execute(): void
    {

        $execution = GApp::data()->get('execution');
        $mode = $execution['input']['mode'] ?? '';
        if ($mode === 'throw') {
            throw new RuntimeException('secret exception containing token');
        }
        if ($mode === 'error') {
            $execution['result']->addError(1001, 'secret business data', ['token' => 'secret']);
        }
        $execution['result']->setData('private', 'secret response body');

    }

}

final class BadPresenter implements PresenterInterface
{
    public function present(GResult $result): void
    {
        throw new RuntimeException('secret presenter diagnostic');
    }
}

final class LoggingTestApp extends GApp
{
    protected static function defaultStages(): array
    {
        return [StartStage::class, ProbeStage::class, FinishStage::class];
    }
}

$writer = new MemoryWriter();
$id = GApp::uuid();
$run = static fn (array $input = [], ?array $stages = null, array $options = []): GResult => LoggingTestApp::run(
    root: dirname(__DIR__), commonConfig: ['name' => 'Logging test', 'data' => ['logging' => [
        'writer' => $writer, 'channel' => 'cli', ...$options,
    ]]], input: $input, stages: $stages, requestId: $id,
);
$result = $run(['token' => 'secret incoming token']);
$assert($result->isSuccess());
$assert(array_column($writer->records, 'event') === ['start', 'finish']);
$assert(array_column($writer->records, 'requestId') === [$id, $id]);
$assert($writer->records[1]['success'] && $writer->records[1]['code'] === 0);
$assert($writer->records[1]['durationMs'] >= 0);
$assert($writer->records[0]['channel'] === 'cli' && $writer->records[0]['application'] === 'Logging test');
$assert((bool) preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/D', $writer->records[0]['timestamp']));
$assert(!str_contains(json_encode($writer->records), 'secret'));

foreach (['error' => 1001, 'throw' => 6] as $mode => $code) {

    $writer->records = [];
    $result = $run(['mode' => $mode]);
    $assert($result->getBusinessCode() === $code);
    $assert(array_column($writer->records, 'event') === ['start', 'finish']);
    $assert(!$writer->records[1]['success'] && $writer->records[1]['code'] === $code);
    $assert(!str_contains(json_encode($writer->records), 'secret'));
    $assert(count($writer->records[1]['stageFailures']) === ($mode === 'throw' ? 1 : 0));

}
$writer->records = [];
$result = $run([], [StartStage::class, PresentationStage::class, FinishStage::class]);
$assert($result->getBusinessCode() === 6 && count($writer->records) === 2);
// An actual presenter failure is also recorded after presentation.
foreach ([
    [['console:wialon@fuel_report', '--token=secret', '--object=123'], ['command' => 'console:wialon@fuel_report']],
    [['help', 'console:wialon@fuel_report'], ['command' => 'help']],
    [['--token=secret'], []],
    [['method' => 'POST', 'path' => '/rest/fuel_report?token=secret#fragment',
        'headers' => ['authorization' => 'secret'], 'post' => ['token' => 'secret']],
        ['method' => 'POST', 'path' => '/rest/fuel_report']],
    [['method' => 'GET', 'path' => "/bad\nsecret"], []],
] as [$input, $expected]) {

    $writer->records = [];
    $run($input);
    $assert($writer->records[0]['request'] === $expected);
    $assert($writer->records[1]['request'] === $expected);
    $assert(!str_contains(json_encode($writer->records), 'secret'));

}
$writer->records = [];
$result = LoggingTestApp::run(
    root: dirname(__DIR__), commonConfig: ['data' => ['logging' => ['writer' => $writer]]],
    stages: [StartStage::class, PresentationStage::class, FinishStage::class], presenter: BadPresenter::class,
);
$assert($result->getBusinessCode() === 6 && $writer->records[1]['stageFailures'][0]['exceptionClass']
    === \Galaxy\Application\Exception\ApplicationFailure::class);
$assert(!str_contains(json_encode($writer->records), 'secret'));
$writer->records = [];
$result = $run([], [StartStage::class, StartStage::class, ProbeStage::class, FinishStage::class, FinishStage::class]);
$assert(count($writer->records) === 2);
$writer->records = [];
$run([], options: ['enabled' => false]);
$assert($writer->records === []);
$writer->fail = true;
$result = $run();
$assert($result->isSuccess() && $result->getConsoleCode() === 0);
$assert(count($result->getWarnings()) === 2);
$assert(!str_contains(json_encode($result->getWarnings()), 'secret'));
$writer->fail = false;
$result = $run([], options: ['channel' => []]);
$assert($result->isSuccess() && count($result->getWarnings()) === 1);
$assert(!GApp::isActive());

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
$writer->records = [];
$run(['method' => 'POST', 'path' => '/', ...$parameters], options: ['startLevel' => 'detailed']);
$assert($writer->records[0]['parameters'] === $parameters);
$assert(!isset($writer->records[1]['details']));
$writer->records = [];
$run(['method' => 'POST', 'path' => '/', ...$parameters]);
$assert(!isset($writer->records[0]['parameters']));
$directory = $argv[2] ?? throw new RuntimeException('Provide an isolated verification directory.');
$directory .= '/' . GApp::uuid();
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
