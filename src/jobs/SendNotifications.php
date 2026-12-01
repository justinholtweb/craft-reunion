<?php

declare(strict_types=1);

namespace justinholtweb\reunion\jobs;

use Craft;
use craft\queue\BaseJob;
use justinholtweb\reunion\Plugin;

/** Tell subscribers, mentioned members or moderators about one post. */
class SendNotifications extends BaseJob
{
    public int $postId = 0;
    public bool $isNewTopic = false;

    public function execute($queue): void
    {
        Plugin::getInstance()->notifications->sendForPost($this->postId, $this->isNewTopic);
    }

    protected function defaultDescription(): ?string
    {
        return Craft::t('reunion', 'Sending forum notifications');
    }
}
