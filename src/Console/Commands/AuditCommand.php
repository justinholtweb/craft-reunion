<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use JustinHoltWeb\Reunion\Services\Counters;

/**
 * `php artisan reunion:maintenance:audit` — report every counter or pointer that disagrees with
 * the posts, without writing anything.
 *
 * Exits 0 when everything agrees and 65 (Reunion 5's `ExitCode::DATAERR`, so scripts and
 * monitoring that check for it keep working) when anything doesn't.
 */
class AuditCommand extends Command
{
    use CraftCommand;

    /** What Reunion 5's `reunion/maintenance/audit` returned for disagreements. */
    public const int EXIT_DATAERR = 65;

    #[\Override]
    protected $signature = 'reunion:maintenance:audit';

    #[\Override]
    protected $description = 'Reports forum counters and last-post pointers that disagree with the posts, without changing anything.';

    #[\Override]
    protected $aliases = ['reunion/maintenance/audit'];

    public function handle(Counters $counters): int
    {
        $problems = $counters->audit();

        if ($problems === []) {
            $this->info('Every counter and pointer agrees with the posts.');

            return self::SUCCESS;
        }

        foreach ($problems as $problem) {
            $this->line((string) $problem);
        }

        $this->error(sprintf('%d disagreements. Run reunion:maintenance:recount to fix them.', count($problems)));

        return self::EXIT_DATAERR;
    }
}
