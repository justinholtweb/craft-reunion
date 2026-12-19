<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Console\Commands;

use CraftCms\Cms\Element\Commands\Resave\ResaveCommand;
use JustinHoltWeb\Reunion\Elements\Post;
use Override;

/**
 * `php artisan reunion:resave:posts` — Craft's resave machinery for forum posts. Reunion 5 added
 * this as `resave/reunion-posts`, which still works.
 *
 * A resave re-renders each post's HTML from its Markdown source through the current sanitizer, so
 * it is also the way to apply a tightened allowlist to every stored post at once rather than as
 * each is next read.
 */
class ResavePostsCommand extends ResaveCommand
{
    #[Override]
    protected $signature = 'reunion:resave:posts'
        .self::DEFAULT_OPTIONS
        .'
        {--topic-id= : Topic ID(s), comma-separated.}
    ';

    #[Override]
    protected $description = 'Re-saves forum posts.';

    #[Override]
    protected $aliases = ['resave/reunion-posts'];

    public function handle(): int
    {
        if (! $this->validateResaveOptions()) {
            return self::FAILURE;
        }

        $criteria = [];

        if ($this->option('topic-id')) {
            $criteria['topicId'] = str((string) $this->option('topic-id'))->explode(',')->map(intval(...))->all();
        }

        return $this->resaveElements(Post::class, $criteria);
    }
}
