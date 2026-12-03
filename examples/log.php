<?php
declare(strict_types=1);

$loader = require (getenv('GALAXY_EXAMPLE_AUTOLOAD') ?: dirname(__DIR__) . '/vendor/autoload.php');

use Galaxy\Logging\GLogger;
use Galaxy\Logging\JsonFileWriter;
use Galaxy\Result\GResult;

$directory = $argv[1] ?? throw new InvalidArgumentException('Supply an absolute log directory.');
$logger = new GLogger(
    new JsonFileWriter($directory),
    '861b307b-31b6-4381-8036-c0d1fa3a48c7',
    'Example',
    'cli',
    ['command' => 'hello'],
);
$logger->start();
$result = new GResult(name: 'Example');
$result->setData('processed', 2);
$logger->finish($result);
