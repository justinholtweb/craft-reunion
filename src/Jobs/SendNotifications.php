<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Jobs;

use CraftCms\Cms\Queue\Job;
use JustinHoltWeb\Reunion\Services\Notifications;

use function CraftCms\Cms\t;

/**
 * Tell subscribers, mentioned members or moderators about one post.
 *
 * Carries only the post's ID: who hears about it, and whether they may still read it, is worked
 * out when the job runs ({@see Notifications::sendForPost()}).
 */
class SendNotifications extends Job
{
    public function __construct(
        public int $postId = 0,
        public bool $isNewTopic = false,
    ) {
        parent::__construct();
    }

    public function handle(Notifications $notifications): void
    {
        $notifications->sendForPost($this->postId, $this->isNewTopic);
    }

    protected function defaultDescription(): string
    {
        return t('Sending forum notifications', category: 'reunion');
    }
}
