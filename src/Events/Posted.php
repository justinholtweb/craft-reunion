<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Events;

use JustinHoltWeb\Reunion\Elements\Post;
use JustinHoltWeb\Reunion\Elements\Topic;

/**
 * A topic was started or a reply posted, after it was saved and after Reunion's own follow-up
 * work (subscriptions, read state, notifications). Replaces Reunion 5's
 * `Posting::EVENT_AFTER_POST` / `PostEvent`.
 *
 * The post may be held (`$post->state` / `$topic->state` other than `live`).
 */
final class Posted
{
    public function __construct(
        public readonly Topic $topic,
        public readonly Post $post,
        public readonly bool $isNewTopic,
    ) {}
}
