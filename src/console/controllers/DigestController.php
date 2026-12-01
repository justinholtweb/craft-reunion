<?php

declare(strict_types=1);

namespace justinholtweb\reunion\console\controllers;

use craft\console\Controller;
use justinholtweb\reunion\Plugin;
use yii\console\ExitCode;

/** `reunion/digest/send` — run hourly from cron. Members are claimed before sending, so overlap is safe. */
class DigestController extends Controller
{
    public function actionSend(): int
    {
        $plugin = Plugin::getInstance();

        if (!$plugin->allows('digests')) {
            $this->stderr("Digests are a Reunion Pro feature.\n");

            return ExitCode::CONFIG;
        }

        $stats = $plugin->digest->sendDue();
        $this->stdout(sprintf("Sent %d digests (%d members had nothing new).\n", $stats['sent'], $stats['empty']));

        return ExitCode::OK;
    }
}
