<?php

declare(strict_types=1);

namespace justinholtweb\reunion\events;

use craft\elements\User;
use justinholtweb\reunion\models\Forum;
use yii\base\Event;

/**
 * Fired after Reunion's own checks, so another plugin can return a verdict.
 *
 * Set `$state` to `pending` (hold for review) or `spam`; leave it `live` to allow. A handler can
 * only make the verdict stricter — Reunion ignores an attempt to turn its own `spam` into `live`.
 */
class CheckSpamEvent extends Event
{
    public ?User $user = null;
    public ?Forum $forum = null;
    public string $title = '';
    public string $source = '';
    public string $kind = 'reply';
    public string $state = 'live';
    public ?string $reason = null;
}
