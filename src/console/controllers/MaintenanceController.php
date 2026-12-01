<?php

declare(strict_types=1);

namespace justinholtweb\reunion\console\controllers;

use craft\console\Controller;
use justinholtweb\reunion\Plugin;
use yii\console\ExitCode;

/**
 * `reunion/maintenance/recount` rebuilds every counter and pointer from source (bbPress's "Repair
 * Forums"); `reunion/maintenance/audit` reports disagreements without writing anything.
 */
class MaintenanceController extends Controller
{
    public function actionRecount(): int
    {
        $stats = Plugin::getInstance()->counters->recount();
        $this->stdout(sprintf("Recounted %d topics, %d forums, %d members; %d topics corrected.\n", $stats['topics'], $stats['forums'], $stats['members'], $stats['fixedTopics']));

        return ExitCode::OK;
    }

    public function actionAudit(): int
    {
        $problems = Plugin::getInstance()->counters->audit();

        if ($problems === []) {
            $this->stdout("Every counter and pointer agrees with the posts.\n");

            return ExitCode::OK;
        }

        foreach ($problems as $problem) {
            $this->stdout($problem . "\n");
        }

        $this->stderr(sprintf("%d disagreements. Run reunion/maintenance/recount to fix them.\n", count($problems)));

        return ExitCode::DATAERR;
    }
}
