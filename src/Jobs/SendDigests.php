<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Jobs;

use CraftCms\Cms\Queue\Job;
use JustinHoltWeb\Reunion\Services\Digest;

use function CraftCms\Cms\t;

/**
 * Send whichever members' digests are due. Queued by the plugin's web fallback trigger.
 *
 * Safe to run twice, or alongside the scheduled `reunion:digest:send`: each member is claimed
 * before anything is sent ({@see Digest::sendDue()}).
 */
class SendDigests extends Job
{
    /** One email per member with a digest due. */
    public int $timeout = 900;

    public function __construct()
    {
        parent::__construct();
    }

    public function handle(Digest $digest): void
    {
        $digest->sendDue();
    }

    protected function defaultDescription(): string
    {
        return t('Sending forum digests', category: 'reunion');
    }
}
