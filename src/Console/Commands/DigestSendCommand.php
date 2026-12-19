<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use JustinHoltWeb\Reunion\Reunion;
use JustinHoltWeb\Reunion\Services\Digest;

/**
 * `php artisan reunion:digest:send` — send whichever members' digests are due (Pro).
 *
 * The plugin schedules it hourly on Laravel's scheduler, so a site running `schedule:run` every
 * minute needs nothing else; it can also go straight in cron. Members are claimed before sending,
 * so overlapping runs (or the web fallback's queue job) are safe.
 */
class DigestSendCommand extends Command
{
    use CraftCommand;

    /** What Reunion 5 returned on Lite (Yii's `ExitCode::CONFIG`). */
    public const int EXIT_CONFIG = 78;

    #[\Override]
    protected $signature = 'reunion:digest:send';

    #[\Override]
    protected $description = 'Sends the forum subscription digests that are due (Reunion Pro).';

    #[\Override]
    protected $aliases = ['reunion/digest/send'];

    public function handle(Digest $digest): int
    {
        if (! Reunion::getInstance()->allows('digests')) {
            $this->error('Digests are a Reunion Pro feature.');

            return self::EXIT_CONFIG;
        }

        $stats = $digest->sendDue();
        $this->info(sprintf('Sent %d digests (%d members had nothing new).', $stats['sent'], $stats['empty']));

        return self::SUCCESS;
    }
}
