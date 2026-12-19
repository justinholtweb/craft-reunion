<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use JustinHoltWeb\Reunion\Services\Counters;

/**
 * `php artisan reunion:maintenance:recount` — rebuild every counter and pointer from source
 * (bbPress's "Repair Forums"). Run it after an import, a restore or a manual database edit.
 */
class RecountCommand extends Command
{
    use CraftCommand;

    #[\Override]
    protected $signature = 'reunion:maintenance:recount';

    #[\Override]
    protected $description = 'Rebuilds every forum, topic and member counter and last-post pointer from the posts.';

    #[\Override]
    protected $aliases = ['reunion/maintenance/recount'];

    public function handle(Counters $counters): int
    {
        $stats = $counters->recount();

        $this->info(sprintf(
            'Recounted %d topics, %d forums, %d members; %d topics corrected.',
            $stats['topics'] ?? 0,
            $stats['forums'] ?? 0,
            $stats['members'] ?? 0,
            $stats['fixedTopics'] ?? 0,
        ));

        return self::SUCCESS;
    }
}
