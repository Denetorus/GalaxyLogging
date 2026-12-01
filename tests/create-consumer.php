<?php
declare(strict_types=1);

$root = $argv[1] ?? throw new InvalidArgumentException('Consumer directory required.');
$package = realpath($argv[2] ?? dirname(__DIR__));
if ($package === false || is_file($root . '/composer.json')) {
    throw new InvalidArgumentException('Require an existing package and a new consumer directory.');
}
if (!is_dir($root) && !mkdir($root, 0700, true)) {
    throw new RuntimeException('Cannot create consumer directory.');
}

$manifest = [
    'name' => 'galaxy-check/logging-consumer',
    'type' => 'project',
    'license' => 'proprietary',
    'require' => ['php' => '>=8.4', 'denetorus/galaxy-logging' => 'dev-master'],
    'repositories' => [[
        'type' => 'path', 'url' => str_replace('\\', '/', $package),
        'options' => ['symlink' => false, 'versions' => ['denetorus/galaxy-logging' => 'dev-master']],
    ]],
];
file_put_contents($root . '/composer.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL);
