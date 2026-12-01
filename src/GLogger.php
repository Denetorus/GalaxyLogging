<?php
declare(strict_types=1);

namespace Galaxy\Logging;

use Galaxy\Result\GResult;
use Throwable;
use InvalidArgumentException;

final class GLogger
{

    private readonly int $startedAt;
    private bool $started = false;
    private bool $finished = false;

    public function __construct(
        private readonly LogWriterInterface $writer,
        private readonly string $requestId,
        private readonly string $application,
        private readonly string $channel,
        private readonly array $request = [],
        private readonly array $config = [],
        private readonly array $parameters = [],
    ) {

        foreach (['startLevel', 'finishLevel'] as $key) {
            if (!in_array($config[$key] ?? 'basic', ['basic', 'detailed'], true)) {
                throw new InvalidArgumentException('Invalid logging level.');
            }
        }
        if (array_key_exists('includeParameters', $config) && array_key_exists('excludeParameters', $config)) {
            throw new InvalidArgumentException('Choose either includeParameters or excludeParameters.');
        }

        foreach (['includeParameters', 'excludeParameters', 'finishFields'] as $key) {

            if (array_key_exists($key, $config)) {

                if (!is_array($config[$key]) || !array_is_list($config[$key])) {
                    throw new InvalidArgumentException('Logging field selection must be a list.');
                }
                foreach ($config[$key] as $field) {
                    if (!is_string($field) || $field === ''
                        || ($key === 'finishFields' && !in_array($field, ['errors', 'warnings', 'data'], true))) {
                        throw new InvalidArgumentException('Invalid logging field selection.');
                    }
                }

            }

        }

        $this->startedAt = hrtime(true);

    }

    public function start(): void
    {

        if ($this->started) {
            return;
        }
        $this->started = true;
        $record = $this->record('start');
        if (($this->config['startLevel'] ?? 'basic') === 'detailed') {
            $record['parameters'] = $this->selectParameters($this->parameters);
        }
        $this->writer->write($record);

    }

    public function finish(GResult $result, array $stageFailures = []): void
    {

        if ($this->finished) {
            return;
        }
        $this->finished = true;
        $failures = [];
        foreach ($stageFailures as $failure) {

            if (is_array($failure) && ($failure['exception'] ?? null) instanceof Throwable) {
                $failures[] = [
                    'stage' => $failure['stage'], 'phase' => $failure['phase'],
                    'exceptionClass' => $failure['exception']::class,
                ];
            }

        }

        $record = $this->record('finish') + [
            'durationMs' => round((hrtime(true) - $this->startedAt) / 1000000, 3),
            'success' => $result->isSuccess(), 'code' => $result->getBusinessCode(),
            'consoleCode' => $result->getConsoleCode(),
            'messages' => count($result->getMessages()), 'warnings' => count($result->getWarnings()),
            'errors' => count($result->getErrors()), 'stageFailures' => $failures,
        ];
        if (($this->config['finishLevel'] ?? 'basic') === 'detailed') {

            $record['details'] = [];
            foreach ($this->config['finishFields'] ?? ['errors', 'warnings'] as $field) {
                $record['details'][$field] = match ($field) {
                    'errors' => array_values($result->getErrors()),
                    'warnings' => array_values($result->getWarnings()),
                    'data' => $result->getAllData(),
                };
            }

        }
        $this->writer->write($record);

    }

    private function selectParameters(array $values): array
    {

        $include = $this->config['includeParameters'] ?? null;
        $exclude = $this->config['excludeParameters'] ?? [];
        $selected = [];
        foreach ($values as $key => $value) {

            if (in_array((string) $key, $exclude, true)) {
                continue;
            }
            if ($include === null || in_array((string) $key, $include, true)) {
                $selected[$key] = $include !== null ? $value : (is_array($value) ? $this->selectParameters($value) : $value);
            } elseif (is_array($value)) {
                $children = $this->selectParameters($value);
                if ($children !== []) {
                    $selected[$key] = $children;
                }
            }

        }
        return $selected;

    }

    private function record(string $event): array
    {
        return [
            'event' => $event, 'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
            'requestId' => $this->requestId, 'application' => $this->application, 'channel' => $this->channel,
            'request' => $this->request,
        ];
    }

}
