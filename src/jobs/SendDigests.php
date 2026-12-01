<?php

declare(strict_types=1);

namespace justinholtweb\reunion\jobs;

use Craft;
use craft\queue\BaseJob;
use justinholtweb\reunion\Plugin;

/** Send whichever members' digests are due. Safe to run twice: each member is claimed first. */
class SendDigests extends BaseJob
{
    public function execute($queue): void
    {
        Plugin::getInstance()->digest->sendDue();
    }

    protected function defaultDescription(): ?string
    {
        return Craft::t('reunion', 'Sending forum digests');
    }
}
