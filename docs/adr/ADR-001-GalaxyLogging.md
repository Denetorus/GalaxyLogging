# ADR-001 — GalaxyLogging

Status: Accepted
Date: 2026-11-28

[Русский](ADR-001-GalaxyLogging.ru.md)

## Purpose and dependencies

GalaxyLogging records structured start/finish events and maintains daily JSONL files. PHP >=8.4,
PSR-4 namespace Galaxy\Logging, Composer package denetorus/galaxy-logging, MIT license.
GalaxyResult ^0.3.0 is required because GLogger::finish accepts GResult. No other runtime package is required.
ext-zip is optional and required only for retention with ZIP archives.

GalaxyApplication is a suggested integration. Only Stages\StartStage and Stages\FinishStage require it;
they implement ApplicationStageInterface and read GApp::data()/requestId(). A missing optional dependency
causes a missing-interface error when loading these Stage classes. Standalone consumers must not load them.
Neither GLogger nor file writing/retention depends on GApp, APP_ROOT, authentication, HTTP or a CLI engine.

Both packages must accept the same installed version of GalaxyResult. The stages are compatible with a GalaxyApplication build that uses GalaxyResult ^0.3.0.

## Public API and records

- LogWriterInterface::write(array $record): void defines the writer boundary.
- GLogger accepts writer, requestId, application name, channel, optional request descriptor, config and parameters.
- start(): void and finish(GResult $result, array $stageFailures = []): void attempt each event at most once per instance.
- JsonFileWriter writes complete JSON lines to UTC YYYY-MM-DD.jsonl files in an explicit absolute local directory.
- JsonFileWriter::deleteBefore(string $date, ?string $archiveDirectory = null): array performs explicit maintenance.
- LogRetention is an internal filesystem implementation, not an additional supported caller API.

The caller supplies the correlation ID; GLogger does not validate or generate UUIDs. Stage integration uses
GApp's requestId. Basic records contain event, UTC timestamp, requestId, application, channel and request.
Finish adds monotonic duration, success, business and console codes, counts and safe stage-failure descriptors.
No HTTP response status is inferred. Direct calls propagate exceptions; Stage integration records a safe warning 7.

startLevel and finishLevel independently select basic (default) or detailed. Detailed start adds parameters.
includeParameters/excludeParameters are mutually exclusive recursive exact, case-sensitive key selectors;
no list means all supplied parameters. An empty include list selects nothing, an empty exclude list excludes nothing.
Detailed finishFields selects errors/warnings/data; defaults to errors and warnings. Selected result sections
contain complete values without automatic redaction. Applications own parameter selection, secrecy and log access.

## Optional stages

StartStage follows any input parser and precedes authentication/routing. It reads logging settings and execution
input from ApplicationData, captures the request descriptor once, creates a GLogger and stores it as loggingRuntime.
HTTP descriptors contain method/path without query or fragment; CLI descriptors contain only a validated first token.
It does not parse command arguments. parameterProvider may supply parsed CLI parameters.
FinishStage follows presentation and uses the shared result and accumulated stage failures.
No stage is installed or scheduled automatically. The application configures its lifecycle explicitly.

## Files and retention

JSON encoding precedes opening files. A directory coordination lock, full-line file lock, write loop and flush
protect cooperating writers. Retention takes an exclusive nonblocking directory lock and verifies sources.
Only regular immediate YYYY-MM-DD.jsonl files strictly before the cutoff and today's UTC date are selected.
Invalid dates, current/future days, unrelated files, subdirectories and links are not deleted.
Paths must be absolute/local without traversal or linked ancestors. UNC/device paths are rejected.

Optional ZIP names contain selected period bounds, creation time and a random suffix. Before deletion, the
closed/reopened archive, manifest, entry count, sizes and SHA-256 are checked, then sources are rechecked.
Preparation/archive failure preserves selected sources. Individual unlink failures are reported; earlier verified
deletions can already have succeeded. The returned shape is archive/deleted/errors. No automatic retention runs.

## Guarantees and checks

Finish precedes final cleanup. Startup errors before StartStage, final cleanup, fatal termination, OOM and power
loss are outside coverage. No transactional audit, tamper resistance or coordination with arbitrary external writers
is promised. Paths and archives must be trusted and access restricted by the deployment.

Standalone logging and retention are tested in an independent installed consumer without GalaxyApplication.
Stage integration is tested separately with GalaxyApplication, including source and installed-package modes.
CI PHP 8.4 checks Composer, runtime installation, logging, retention, optional ZIP and strict PSR-4 autoloading.
See [README](../../README.md) for executable examples, configuration and test commands.
