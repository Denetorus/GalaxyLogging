<?php
declare(strict_types=1);

namespace Galaxy\Logging\Stages;

use Galaxy\Application\ApplicationStageInterface;
use Galaxy\Application\GApp;
use Galaxy\Logging\GLogger;
use Throwable;

final class FinishStage implements ApplicationStageInterface
{

    public function execute(): void
    {

        $data = GApp::data();
        $logger = $data->has('loggingRuntime') ? $data->get('loggingRuntime') : null;
        if (!$logger instanceof GLogger) {
            return;
        }

        $execution = $data->get('execution');
        try {
            $logger->finish($execution['result'], $execution['stageFailures'] ?? []);
        } catch (Throwable) {
            $execution['result']->addWarning(7, 'Request logging failed.', ['event' => 'finish']);
        }

    }

}
