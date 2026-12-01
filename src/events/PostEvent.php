<?php

declare(strict_types=1);

namespace justinholtweb\reunion\events;

use justinholtweb\reunion\elements\Post;
use justinholtweb\reunion\elements\Topic;
use yii\base\Event;

/** A topic was started or a reply posted, after it was saved. */
class PostEvent extends Event
{
    public ?Topic $topic = null;
    public ?Post $post = null;
    public bool $isNewTopic = false;
}
