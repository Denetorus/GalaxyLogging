# GalaxyLogging

Standalone structured logging for PHP >=8.4. Namespace Galaxy\Logging.
MIT. Copyright (c) 2026 Mylnikov Denis. [Русский](README.ru.md).

## Installation

Version **0.2.0** is available from [Packagist](https://packagist.org/packages/denetorus/galaxy-logging):

```sh
composer require denetorus/galaxy-logging:0.2.0
```

Required: PHP >=8.4 and GalaxyResult ^0.3.0 from Packagist. GalaxyApplication is only suggested;
Composer does not install it automatically. Only `Stages\StartStage` and `Stages\FinishStage` require it,
including ApplicationStageInterface and GApp::data()/requestId(). Install a compatible GalaxyApplication
before loading either Stage. It is currently available as a local development component. Without it,
loading these Stage classes raises a missing-interface error; there is no fallback or automatic installation.

GLogger, JsonFileWriter, LogWriterInterface and retention work without GalaxyApplication or APP_ROOT.
The caller supplies requestId; GLogger does not generate or validate UUIDs. The enabled/directory/parameterProvider
configuration and automatic request extraction below belong to Stage integration. Direct callers supply their own
writer, request descriptor and parameters. Use absolute local log paths outside the public document root.

[Architecture](docs/adr/ADR-001-GalaxyLogging.md) · [MIT license](LICENSE)

## Standalone example

```php
<?php
require __DIR__ . '/vendor/autoload.php';

use Galaxy\Logging\GLogger;
use Galaxy\Logging\JsonFileWriter;
use Galaxy\Result\GResult;

$logger = new GLogger(
    new JsonFileWriter(__DIR__ . '/var/log'),
    '861b307b-31b6-4381-8036-c0d1fa3a48c7',
    'Example',
    'cli',
    ['command' => 'example'],
);
$logger->start();
$result = new GResult(name: 'Example');
$result->setData('processed', 2);
$logger->finish($result);
```

## Verification modes

`composer test` checks standalone operation with no GalaxyApplication installed.
`php tests/standalone.php AUTOLOAD ABSOLUTE_VERIFICATION_DIRECTORY` tests an installed package.
`php tests/create-consumer.php CONSUMER_ROOT PACKAGE_ROOT` creates a local path consumer for unpublished-package
verification; GalaxyResult comes from Packagist. CI PHP 8.4 checks this consumer, retention and optional ZIP behavior.

`tests/run.php` below additionally requires GalaxyApplication. Add `--installed` as its final argument to test
installed Logging classes without a source autoload override. Worker processes retain the same mode.


## Stages and configuration

Place StartStage after any required input-parsing stage but before authentication/routing, and FinishStage
last, after PresentationStage. Both implement ApplicationStageInterface and use no constructor arguments.
They read GApp::data(), linking records by GApp::requestId(). loggingRuntime is reserved for the per-run GLogger.

```php
commonConfig: ['data' => ['logging' => [
    'enabled' => true,
    'directory' => $root . '/var/log',
    'channel' => 'http',
    'startLevel' => 'detailed',
    'excludeParameters' => ['token'],
    'finishLevel' => 'detailed',
    'finishFields' => ['errors', 'warnings', 'data'],
]]],
```

Levels are basic (default) and detailed, independently for startLevel and finishLevel.
Basic records retain the previous compact schema. Detailed start adds parameters. Detailed finish adds details.
Top-level errors/warnings/messages remain counts; details.errors/details.warnings contain complete entry arrays
including code, text, context, UID/originPath and consoleCode where applicable. details.data is getAllData().
finishFields defaults to ['errors','warnings']; choose any subset of errors/warnings/data, or [] for no sections.

### Parameter selection

- No includeParameters/excludeParameters: all supplied parameters are logged.
- includeParameters: only matching keys; [] selects nothing.
- excludeParameters: all except matching keys; [] excludes nothing.
- Both lists together are invalid. Lists must contain nonempty strings, compared exactly and case-sensitively.
- Matching applies recursively by key name. Including a container key selects its whole subtree;
  excluding a container removes its whole subtree. Array indices can be selected by string representation.
- Parameter lists apply only to start parameters, not result details. Detailed result sections are unredacted.

StartStage uses already parsed query/post/json collections for HTTP; it never reparses raw bodies or copies headers/files.
Optional parameterProvider: Closure(array $input):array supplies parameters for other inputs, including CLI.
GAtomWialon uses its native CLI InputParser and CommandInput::getOptions()/getArguments(), preserving flags/repeats
and the -- separator. Logging itself implements no CLI parser. It does not modify the controller input.

Without exclusions, secrets inside parameters are logged deliberately. Result data/error contexts may also contain
secrets when selected. The application owns selection and log access. No implicit secret-name blacklist is applied.

## Records and writer

Each record has event, timestamp UTC, requestId, application, channel, request.
Request is captured once: HTTP method/path without query or fragment, or first CLI command token without further args.
Path is not decoded/normalized and may itself be sensitive. CLI command pattern: [A-Za-z_][A-Za-z0-9_:@.-]*.
Unsupported input produces request:[]; HTTP requires uppercase method and an absolute path without control chars.
Finish adds monotonic durationMs, success, business code, consoleCode, message/warning/error counts,
and stageFailures (stage/phase/exceptionClass, no exception messages/traces).
No HTTP status is inferred. Direct GLogger callers supply trusted request/config/parameters as optional final arguments.

JsonFileWriter writes UTC YYYY-MM-DD.jsonl under directory (default APP_ROOT/var/log).
Use an absolute local path outside the public document root. Directory is created as needed.
A file lock spans the full JSON line and flush; partial writes are retried. Encoding occurs before opening the file.
writer:LogWriterInterface can replace the file writer; channel defaults to application, enabled to true.
Omit stages or use enabled:false to disable. Start/finish attempts are idempotent per run, even after failed writes.
A failed start write still permits finish; invalid configuration prevents logger creation and both records.
Logging failure adds safe framework warning 7 with event start/finish, preserving success/consoleCode.

## Boundaries

Finish reflects stages/presenter BEFORE cleanup. Boot/config/container errors before start, final cleanup/release,
process termination/fatal/OOM and power loss are not covered; a start without finish is possible.
When parsing precedes StartStage its duration excludes parsing. Warning after presentation cannot change emitted output.
This is not a transactional/tamper-proof audit. Retention, directory ACLs and disk monitoring belong to deployment.
No automatic log deletion, retries across runs, or distributed delivery guarantees.

## Checks

```text
php tests/run.php PATH_TO_DEPENDENCY_AUTOLOAD ABSOLUTE_VERIFICATION_DIRECTORY
```

Exercises levels, selectors, details, lifecycle failures, disabled logging, writer errors and concurrent writers.
No public API calls.

## Deleting old daily logs

Explicit maintenance API; never invoked automatically by the stages:

```php
$writer = new JsonFileWriter($root . '/var/log');
$result = $writer->deleteBefore(
    '2026-11-01',
    archiveDirectory: $root . '/var/log-archives',
);
```

Only immediate regular files named exactly YYYY-MM-DD.jsonl with a valid calendar date strictly BEFORE cutoff
AND before today's UTC date are eligible. The cutoff day, current/future days, subdirectories, links and other files
are untouched. Dates are strict Y-m-d; invalid cutoff throws InvalidArgumentException. Paths must be absolute/local,
without .. or symlink ancestors. Invalid/inaccessible paths produce a preparation error, without deletion.
A missing log directory or empty selection returns empty lists; no archive is created.

Without archiveDirectory, eligible files are deleted directly. ZIP is optional (ext-zip is suggested, not required
for normal logging/plain cleanup). With an archive directory, a unique ZIP is created, closed, reopened read-only
with consistency checking, and every entry is streamed and checked for exact size and SHA-256 against manifest.json.
The manifest itself and exact entry count are also checked. Source size/hash are rechecked before any deletion.
The name contains the first and last ACTUALLY selected file dates, UTC creation time and random suffix:
logs_2026-10-01_2026-10-31_20261125T143052Z_a83f92c15bbd0021.zip. Gaps in dates are allowed.
Existing archives are never overwritten. On preparation/archive/verification failure ALL selected sources remain.
An unsuccessful ZIP attempt may leave an unverified archive file; archive in the returned result stays null.
No potentially incomplete archive is treated as permission to delete logs.

Return shape: ['archive'=>?string, 'deleted'=>list<string>, 'errors'=>list<array>].
archive is the full verified ZIP path; deleted contains basenames. Errors contain file (basename or null), operation
and a safe message. Individual unlink failures are reported and that source remains; other verified files may
already have been deleted. A verified ZIP is kept even if later source verification/unlink fails.

Writer and cleanup coordinate through .galaxy-logging.lock: writers take a shared directory lock, cleanup takes
an exclusive nonblocking lock and shared per-file read locks. If busy, cleanup returns an error without deletion;
callers may retry later. Upgrade all writers before using concurrent maintenance; arbitrary external processes
that ignore these locks, hostile directory modifications and old writer versions are outside this coordination.
Keep log/archive directories trusted and restrict access. Archive storage must protect the same data as logs.
Cleanup does not rewrite/truncate entries within a daily file. No recursive deletion is performed.

```text
php tests/retention.php DEPENDENCY_AUTOLOAD ABSOLUTE_VERIFICATION_DIRECTORY
php -n tests/retention-nozip.php ABSOLUTE_VERIFICATION_DIRECTORY
```

For an installed-package test pass --installed as the final argument to retention.php.

GalaxyResult 0.3 uses getBusinessCode(). Finish records keep the JSON key code; its value is the business code. Console codes remain separate.

Lifecycle stages require a GalaxyApplication build compatible with GalaxyResult ^0.3.0. Integration was verified with the current development build of GalaxyApplication and GalaxyResult 0.3.0 from Packagist.
