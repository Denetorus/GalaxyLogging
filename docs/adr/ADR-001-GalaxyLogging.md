# ADR-001 — GalaxyLogging

Status: Accepted
Date: 2026-11-28

[Русский](ADR-001-GalaxyLogging.ru.md)

## Purpose and dependencies

GalaxyLogging records structured start/finish events and maintains daily JSONL files. PHP >=8.4,
PSR-4 namespace Galaxy\Logging, Composer package denetorus/galaxy-logging, MIT license.
GalaxyResult ^0.3.0 is required because GLogger::finish accepts GResult. No other runtime package is required.
ext-zip is optional and required only for retention with ZIP archives.

The caller supplies metadata and parameters and chooses when to record events.

## Public API and records

- LogWriterInterface::write(array $record): void defines the writer boundary.
- GLogger accepts writer, requestId, application name, channel, optional request descriptor, config and parameters.
- start(): void and finish(GResult $result, array $stageFailures = [], ?array $lifecycleFailure = null): void attempt each event at most once per instance.
- JsonFileWriter writes complete JSON lines to UTC YYYY-MM-DD.jsonl files in an explicit absolute local directory.
- JsonFileWriter::deleteBefore(string $date, ?string $archiveDirectory = null): array performs explicit maintenance.
- LogRetention is an internal filesystem implementation, not an additional supported caller API.

The caller supplies the correlation ID; GLogger does not validate or generate UUIDs.
Finish adds monotonic duration, success, business and console codes, counts and safe stage-failure descriptors.
No HTTP response status is inferred. Write failures propagate to the caller.

startLevel and finishLevel independently select basic (default) or detailed. Detailed start adds parameters.
includeParameters/excludeParameters are mutually exclusive recursive exact, case-sensitive key selectors;
no list means all supplied parameters. An empty include list selects nothing, an empty exclude list excludes nothing.
Detailed finishFields selects errors/warnings/data; defaults to errors and warnings. Selected result sections
contain complete values without automatic redaction. Applications own parameter selection, secrecy and log access.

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

Abrupt termination can leave a start record without a finish record. The caller supplies failure summaries.

Standalone logging and retention are tested in an independent installed consumer without GalaxyApplication.
CI PHP 8.4 checks Composer, runtime installation, logging, retention, optional ZIP and strict PSR-4 autoloading.
See [README](../../README.md) for executable examples, configuration and test commands.
