<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Tests;

use CraftCms\Cms\Edition;
use CraftCms\Cms\Plugin\Testing\PluginTestCase;
use CraftCms\Cms\Support\Facades\Plugins;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use JustinHoltWeb\Reunion\Reunion;
use JustinHoltWeb\Reunion\Tests\Support\BuildsForums;
use Override;

abstract class TestCase extends PluginTestCase
{
    use BuildsForums;

    /**
     * The settings every suite starts from: throttles, the submit timer and Akismet off, mail sent
     * inline (to Laravel's array mailer), so a test only sees the defence it switches on itself.
     */
    public const array BASELINE = [
        'notificationsEnabled' => true,
        'queueNotifications' => false,
        'minSecondsBetweenPosts' => 0,
        'maxTopicsPerHour' => 0,
        'maxPostsPerHour' => 0,
        'minSubmitSeconds' => 0,
        'moderationMode' => 'none',
        'blockedWords' => null,
        'akismetKey' => null,
        'trustEnabled' => false,
        'newMemberLinkLimit' => 5,
        'editWindowMinutes' => 60,
        'reportThreshold' => 2,
        'allowImages' => false,
        'forumPath' => 'forums',
        'autoSubscribeOwnTopics' => true,
        'autoSubscribeOnReply' => false,
    ];

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        // Per-user permissions (a moderator of one forum, a member of a restricted one) are Pro.
        Edition::set(Edition::Pro);
        Mail::fake();

        $this->settings(self::BASELINE);
        $this->pro();
    }

    /**
     * SQLite only enforces foreign keys when asked, and the pragma is ignored inside a
     * transaction, so it's set just before each test's transaction starts. Reunion leans on its
     * cascades: a topic's posts, subscriptions and reads go with it.
     */
    #[Override]
    public function beginDatabaseTransaction(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('PRAGMA foreign_keys = ON');
        }

        parent::beginDatabaseTransaction();
    }

    /** @param array<string, mixed> $values */
    protected function settings(array $values): void
    {
        $settings = Reunion::getInstance()->getSettings();

        foreach ($values as $key => $value) {
            $settings->$key = $value;
        }
    }

    /**
     * Reunion Pro. Switched through Craft, so the edition is in the (rolled-back) project config
     * too: a request re-applies the stored edition, and an in-memory switch alone would turn
     * every HTTP test into a Lite one.
     */
    protected function pro(): void
    {
        $this->edition(Reunion::EDITION_PRO);
    }

    protected function lite(): void
    {
        $this->edition(Reunion::EDITION_LITE);
    }

    private function edition(string $edition): void
    {
        Plugins::switchEdition('reunion', $edition);
        Reunion::getInstance()->edition = $edition;
        $this->resetServices();
    }

    /** Forget what the services memoised: the forum tree, access answers, bans. */
    protected function resetServices(): void
    {
        $reunion = Reunion::getInstance();
        $reunion->forums->reset();
        $reunion->access->reset();

        if (method_exists($reunion->members, 'reset')) {
            $reunion->members->reset();
        }
    }
}
