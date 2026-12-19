<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Console\Commands;

use CraftCms\Cms\Element\Commands\Resave\ResaveCommand;
use JustinHoltWeb\Reunion\Elements\Topic;
use Override;

/**
 * `php artisan reunion:resave:topics` — Craft's resave machinery (`--queue`, `--element-id`,
 * `--status`, `--set`/`--to`, `--update-search-index`, …) for forum topics. Reunion 5 added this
 * as `resave/reunion-topics`, which still works.
 *
 * Resaving never moves a counter: the topic's save hook only writes counters when its state or
 * forum actually changes.
 */
class ResaveTopicsCommand extends ResaveCommand
{
    #[Override]
    protected $signature = 'reunion:resave:topics'
        .self::DEFAULT_OPTIONS
        .'
        {--forum-id= : Forum ID(s), comma-separated.}
    ';

    #[Override]
    protected $description = 'Re-saves forum topics.';

    #[Override]
    protected $aliases = ['resave/reunion-topics'];

    public function handle(): int
    {
        if (! $this->validateResaveOptions()) {
            return self::FAILURE;
        }

        $criteria = [];

        if ($this->option('forum-id')) {
            $criteria['forumId'] = str((string) $this->option('forum-id'))->explode(',')->map(intval(...))->all();
        }

        return $this->resaveElements(Topic::class, $criteria);
    }
}
