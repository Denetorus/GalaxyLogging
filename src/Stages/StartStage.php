<?php
declare(strict_types=1);

namespace Galaxy\Logging\Stages;

use Galaxy\Application\ApplicationStageInterface;
use Galaxy\Application\GApp;
use Galaxy\Logging\GLogger;
use Galaxy\Logging\JsonFileWriter;
use Galaxy\Logging\LogWriterInterface;
use InvalidArgumentException;
use Throwable;

final class StartStage implements ApplicationStageInterface
{

    public function execute(): void
    {

        $data = GApp::data();
        if ($data->has('loggingRuntime')) {
            return;
        }

        try {

            $config = $data->has('logging') ? $data->get('logging') : [];
            if (!is_array($config) || !is_bool($config['enabled'] ?? true)) {
                throw new InvalidArgumentException('Invalid logging configuration.');
            }
            if (($config['enabled'] ?? true) === false) {
                return;
            }

            $channel = $config['channel'] ?? 'application';
            if (!is_string($channel) || $channel === '') {
                throw new InvalidArgumentException('Invalid logging channel.');
            }

            $writer = $config['writer'] ?? new JsonFileWriter($config['directory'] ?? APP_ROOT . '/var/log');
            if (!$writer instanceof LogWriterInterface) {
                throw new InvalidArgumentException('Invalid log writer.');
            }

            $parameters = [];
            if (($config['startLevel'] ?? 'basic') === 'detailed') {

                $input = $data->get('execution')['input'];
                $provider = $config['parameterProvider'] ?? null;
                if ($provider !== null && !$provider instanceof \Closure) {
                    throw new InvalidArgumentException('Parameter provider must be a Closure.');
                }

                $parameters = $provider === null ? array_intersect_key($input, array_flip(['query', 'post', 'json']))
                    : $provider($input);
                if (!is_array($parameters)) {
                    throw new InvalidArgumentException('Parameters must be an array.');
                }

            }

            $logger = new GLogger(
                $writer, GApp::requestId(), $data->get('name'), $channel,
                $this->describeRequest($data->get('execution')['input']), $config, $parameters,
            );
            $data->set('loggingRuntime', $logger);
            $logger->start();

        } catch (Throwable) {
            $data->get('execution')['result']->addWarning(7, 'Request logging failed.', ['event' => 'start']);
        }

    }

    private function describeRequest(array $input): array
    {

        if (array_is_list($input)) {
            $command = $input[0] ?? null;
            if (is_string($command) && preg_match('/\A[A-Za-z_][A-Za-z0-9_:@.-]*\z/D', $command)) {
                return ['command' => $command];
            }
            return [];
        }

        $method = $input['method'] ?? null;
        $path = $input['path'] ?? null;
        if (!is_string($method) || !preg_match('/\A[A-Z]+\z/D', $method)
            || !is_string($path) || !str_starts_with($path, '/') || preg_match('/[\x00-\x1f\x7f]/', $path)) {
            return [];
        }
        return ['method' => $method, 'path' => preg_split('/[?#]/', $path, 2)[0]];

    }

}
