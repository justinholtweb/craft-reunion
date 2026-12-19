<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Cp\Data\NavItem;
use CraftCms\Cms\GarbageCollection\Events\RunningGarbageCollection;
use CraftCms\Cms\Plugin\Plugin;
use CraftCms\Cms\ProjectConfig\Events\ProjectConfigRebuilt;
use CraftCms\Cms\ProjectConfig\ProjectConfig as ProjectConfigService;
use CraftCms\Cms\Support\Facades\Plugins;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\Twig\Variables\CraftVariable;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\User\Data\Permission;
use CraftCms\Cms\View\Events\TemplateGlobalsResolving;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use JustinHoltWeb\Reunion\Console\Commands\AuditCommand;
use JustinHoltWeb\Reunion\Console\Commands\DigestSendCommand;
use JustinHoltWeb\Reunion\Console\Commands\RecountCommand;
use JustinHoltWeb\Reunion\Console\Commands\ResavePostsCommand;
use JustinHoltWeb\Reunion\Console\Commands\ResaveTopicsCommand;
use JustinHoltWeb\Reunion\Cp\SettingsScreen;
use JustinHoltWeb\Reunion\Elements\Post;
use JustinHoltWeb\Reunion\Elements\Topic;
use JustinHoltWeb\Reunion\Jobs\SendDigests;
use JustinHoltWeb\Reunion\Models\Edition;
use JustinHoltWeb\Reunion\Models\Forum;
use JustinHoltWeb\Reunion\Models\Settings;
use JustinHoltWeb\Reunion\Services\Access;
use JustinHoltWeb\Reunion\Services\Analytics;
use JustinHoltWeb\Reunion\Services\Attachments;
use JustinHoltWeb\Reunion\Services\Content;
use JustinHoltWeb\Reunion\Services\Counters;
use JustinHoltWeb\Reunion\Services\Digest;
use JustinHoltWeb\Reunion\Services\Forums;
use JustinHoltWeb\Reunion\Services\Integrations;
use JustinHoltWeb\Reunion\Services\Members;
use JustinHoltWeb\Reunion\Services\Moderation;
use JustinHoltWeb\Reunion\Services\Notifications;
use JustinHoltWeb\Reunion\Services\Polls;
use JustinHoltWeb\Reunion\Services\Posting;
use JustinHoltWeb\Reunion\Services\Reactions;
use JustinHoltWeb\Reunion\Services\Reads;
use JustinHoltWeb\Reunion\Services\Reports;
use JustinHoltWeb\Reunion\Services\Spam;
use JustinHoltWeb\Reunion\Services\Subscriptions;
use JustinHoltWeb\Reunion\Variables\ReunionVariable;
use Override;
use Throwable;

use function CraftCms\Cms\currentUserElement;
use function CraftCms\Cms\t;

/**
 * Reunion — a discussion forum for Craft CMS, in the spirit of bbPress.
 *
 * Forums are project config; topics and posts are Craft elements; members are Craft users; access
 * is Craft's user groups and permissions; notifications are Craft system messages. What the
 * plugin adds is the forum itself and the invariants a forum lives or dies by: counters and
 * last-post pointers that stay right under concurrent posting, a front door that assumes every
 * post is hostile, and an access gate applied in SQL.
 *
 * Services are container singletons. Each is also a read-only property here, so Reunion 5 code
 * that reads `Reunion::getInstance()->forums` keeps working.
 *
 * @method Settings getSettings()
 */
class Reunion extends Plugin
{
    public const string EDITION_LITE = 'lite';

    public const string EDITION_PRO = 'pro';

    /** Reunion 5's schema was 1.0.1; the bump runs the Craft 6 upgrade migration. */
    public string $schemaVersion = '6.0.0';

    /**
     * Sites upgrade from Reunion 5.0.0, so every Reunion 5 migration has run and
     * `database/migrations/Install.php` can describe the final schema.
     */
    public string $minVersionRequired = '5.0.0';

    public bool $hasCpSection = true;

    public bool $hasCpSettings = true;

    protected array $elementTypes = [
        Topic::class,
        Post::class,
    ];

    protected array $commands = [
        RecountCommand::class,
        AuditCommand::class,
        DigestSendCommand::class,
        ResaveTopicsCommand::class,
        ResavePostsCommand::class,
    ];

    /**
     * The shipped front end. A leading underscore keeps the templates out of URL routing; a
     * site's own `templates/reunion/<name>.twig` (Reunion 5's override path) or
     * `templates/_reunion/<name>.twig` wins over the file here.
     */
    protected array $siteTemplateRoots = [
        '_reunion' => __DIR__.'/../resources/site',
    ];

    /** The front end's stylesheet and script, published to `public/vendor/<package>/site`. */
    protected array $publishables = [
        __DIR__.'/../resources/dist/site' => 'site',
    ];

    /**
     * The control panel's styles and its one script, which only asks for confirmation on forms
     * marked `data-reunion-confirm`. Craft 6 loads these on every CP page.
     */
    protected array $styles = [
        __DIR__.'/../resources/css/reunion-cp.css' => 'css/reunion-cp.css',
    ];

    protected array $scripts = [
        __DIR__.'/../resources/js/reunion-cp.js' => 'js/reunion-cp.js',
    ];

    /** @var list<class-string> */
    private const array SERVICES = [
        Forums::class, Access::class, Counters::class, Content::class, Posting::class, Spam::class,
        Members::class, Subscriptions::class, Reads::class, Notifications::class, Moderation::class,
        Reports::class, Reactions::class, Polls::class, Attachments::class, Digest::class,
        Analytics::class, Integrations::class,
    ];

    // Services, as Reunion 5 exposed them.
    // -------------------------------------------------------------------------

    public Forums $forums { get => $this->app->make(Forums::class); }

    public Access $access { get => $this->app->make(Access::class); }

    public Counters $counters { get => $this->app->make(Counters::class); }

    public Content $content { get => $this->app->make(Content::class); }

    public Posting $posting { get => $this->app->make(Posting::class); }

    public Spam $spam { get => $this->app->make(Spam::class); }

    public Members $members { get => $this->app->make(Members::class); }

    public Subscriptions $subscriptions { get => $this->app->make(Subscriptions::class); }

    public Reads $reads { get => $this->app->make(Reads::class); }

    public Notifications $notifications { get => $this->app->make(Notifications::class); }

    public Moderation $moderation { get => $this->app->make(Moderation::class); }

    public Reports $reports { get => $this->app->make(Reports::class); }

    public Reactions $reactions { get => $this->app->make(Reactions::class); }

    public Polls $polls { get => $this->app->make(Polls::class); }

    public Attachments $attachments { get => $this->app->make(Attachments::class); }

    public Digest $digest { get => $this->app->make(Digest::class); }

    public Analytics $analytics { get => $this->app->make(Analytics::class); }

    public Integrations $integrations { get => $this->app->make(Integrations::class); }

    #[Override]
    public static function editions(): array
    {
        return [self::EDITION_LITE, self::EDITION_PRO];
    }

    public function isPro(): bool
    {
        return $this->is(self::EDITION_PRO, '>=');
    }

    /** Whether a Pro feature is available, by the name of its {@see Edition} method. */
    public function allows(string $feature): bool
    {
        $method = 'allows'.ucfirst($feature);

        return method_exists(Edition::class, $method) ? Edition::$method($this->isPro()) : $this->isPro();
    }

    #[Override]
    protected static function createSettings(): Settings
    {
        return new Settings;
    }

    #[Override]
    public function settingsUi(UiContext $context = new UiContext): Ui
    {
        return $this->app->make(SettingsScreen::class)->ui($context);
    }

    public function register(): void
    {
        parent::register();

        // Each memoises something for the request: the forum tree, access answers, the fresh
        // connection, rendered Markdown configuration, Akismet's verdicts.
        foreach (self::SERVICES as $service) {
            $this->app->singleton($service);
        }
    }

    public function boot(): void
    {
        $this->app->bind(Settings::class, fn () => $this->getSettings());

        $this->registerProjectConfig();
        $this->registerTemplateVariable();
        $this->registerDigestFallback();

        Event::listen(RunningGarbageCollection::class, fn () => $this->collectGarbage());
    }

    // Install
    // -------------------------------------------------------------------------

    #[Override]
    protected function afterInstall(): void
    {
        if (ProjectConfig::isApplyingExternalChanges()) {
            return;
        }

        // Craft installs a plugin before it registers and boots it, so the forum handlers that
        // mirror project config into rows aren't listening yet.
        $this->registerProjectConfig();

        // One category and one forum, so the front end shows something on day one.
        if ($this->forums->getAllForums() === []) {
            $category = new Forum;
            $category->name = 'Community';
            $category->handle = 'community';
            $category->slug = 'community';
            $category->type = Forum::TYPE_CATEGORY;

            if ($this->forums->saveForum($category)) {
                $forum = new Forum;
                $forum->name = 'General discussion';
                $forum->handle = 'general';
                $forum->slug = 'general';
                $forum->description = 'Introduce yourself and talk about anything.';
                $forum->parentId = $category->id;
                $forum->parentUid = $category->uid;
                $this->forums->saveForum($forum);
            }
        }
    }

    /**
     * Uninstalling drops the tables; this takes the forums' project config with them, or a
     * reinstall would come back with config describing forums whose rows never return. Events
     * are muted: the tables the handlers write to were dropped a moment ago.
     */
    #[Override]
    protected function afterUninstall(): void
    {
        $projectConfig = $this->app->make(ProjectConfigService::class);

        if ($projectConfig->isApplyingExternalChanges()) {
            return;
        }

        $muteEvents = $projectConfig->muteEvents;
        $projectConfig->muteEvents = true;

        try {
            $projectConfig->remove('reunion', 'Remove the Reunion configuration');
        } finally {
            $projectConfig->muteEvents = $muteEvents;
        }
    }

    // Registration
    // -------------------------------------------------------------------------

    /**
     * Registered on every request, never only in the CP: Craft drops unknown permission names when
     * it saves a group, so a console `project-config/apply` would otherwise strip them.
     *
     * Per-forum permissions are **not** nested under an "every forum" permission — Craft drops a
     * nested permission whose parent isn't granted, so they could never be given alone. Posting
     * nests under viewing (an action under its item), which is safe.
     */
    #[Override]
    protected function getPermissions(): array
    {
        $permissions = [
            new Permission(key: Access::PERMISSION_MODERATE_ALL, label: t('Moderate every forum', category: 'reunion')),
            new Permission(key: Access::PERMISSION_MANAGE_FORUMS, label: t('Manage forums', category: 'reunion')),
            new Permission(key: Access::PERMISSION_MANAGE_MEMBERS, label: t('Manage members and bans', category: 'reunion')),
            new Permission(key: Access::PERMISSION_VIEW_ANALYTICS, label: t('View forum analytics', category: 'reunion')),
        ];

        try {
            foreach ($this->forums->getAllForums() as $forum) {
                $permissions[] = new Permission(
                    key: Access::moderatePermission($forum),
                    label: t('Moderate “{name}”', ['name' => $forum->name], category: 'reunion'),
                );
                $permissions[] = new Permission(
                    key: Access::viewPermission($forum),
                    label: t('Read “{name}” when it is restricted', ['name' => $forum->name], category: 'reunion'),
                    nested: collect([
                        new Permission(
                            key: Access::postPermission($forum),
                            label: t('Post in “{name}” when posting is restricted', ['name' => $forum->name], category: 'reunion'),
                        ),
                    ]),
                );
            }
        } catch (Throwable) {
            // Before the tables exist.
        }

        return $permissions;
    }

    #[Override]
    protected function getSystemMessages(): array
    {
        return Notifications::systemMessages();
    }

    /**
     * Digests go out from Laravel's scheduler when the site runs it (`schedule:run` every minute),
     * and from {@see registerDigestFallback()} when it doesn't. Sending is idempotent per member
     * and period, so both firing is harmless.
     */
    #[Override]
    protected function schedule(Schedule $schedule): void
    {
        $schedule->command(DigestSendCommand::class)
            ->hourly()
            ->withoutOverlapping(30)
            ->when(fn () => $this->isPro());
    }

    private bool $projectConfigRegistered = false;

    private function registerProjectConfig(): void
    {
        if ($this->projectConfigRegistered) {
            return;
        }

        $this->projectConfigRegistered = true;
        $forums = $this->forums;

        ProjectConfig::onAdd(Forums::CONFIG_KEY.'.{uid}', $forums->handleChangedForum(...))
            ->onUpdate(Forums::CONFIG_KEY.'.{uid}', $forums->handleChangedForum(...))
            ->onRemove(Forums::CONFIG_KEY.'.{uid}', $forums->handleDeletedForum(...));

        Event::listen(ProjectConfigRebuilt::class, function (ProjectConfigRebuilt $event): void {
            $event->config['reunion']['forums'] = $this->forums->rebuildProjectConfig();
        });
    }

    /**
     * `craft.reunion` in Twig, as in Reunion 5, and a `reunion` global that Blade templates can
     * use too (`$reunion->topics(...)`).
     */
    private function registerTemplateVariable(): void
    {
        CraftVariable::macro('reunion', fn () => app(ReunionVariable::class));

        Event::listen(TemplateGlobalsResolving::class, function (TemplateGlobalsResolving $event): void {
            $event->globals['reunion'] ??= app(ReunionVariable::class);
        });
    }

    /**
     * The digest's fallback trigger for sites without the scheduler: a cache check at the end of
     * a web request, at most hourly, with the work in a queue job.
     */
    private function registerDigestFallback(): void
    {
        if ($this->app->runningInConsole()) {
            return;
        }

        $this->app->terminating(function (): void {
            try {
                if (! $this->isPro() || ! Cms::isInstalled() || Plugins::isPluginUpdatePending($this)) {
                    return;
                }

                if (Cache::add('reunion:digest:checked', time(), 3600)) {
                    SendDigests::dispatch();
                }
            } catch (Throwable $e) {
                Log::warning('Could not check the forum digest schedule: '.$e->getMessage());
            }
        });
    }

    /**
     * Housekeeping on Craft's garbage collection: read rows past the unread horizon and expired
     * bans. A named method so tests can call it without running every plugin's GC.
     */
    public function collectGarbage(): void
    {
        try {
            $this->reads->prune();
            $this->members->pruneExpiredBans();
        } catch (Throwable $e) {
            Log::warning('Reunion garbage collection failed: '.$e->getMessage());
        }
    }

    // Control panel
    // -------------------------------------------------------------------------

    #[Override]
    public function getCpNavItem(): NavItem|array|null
    {
        $item = parent::getCpNavItem();
        $user = currentUserElement();

        if (! $item instanceof NavItem || $user === null) {
            return null;
        }

        $access = $this->access;
        $isModerator = $access->isModerator($user);
        $subnav = [];

        if ($isModerator) {
            $subnav[] = new NavItem()->label(t('Topics', category: 'reunion'))->href('reunion/topics');
            $subnav[] = new NavItem()->label(t('Posts', category: 'reunion'))->href('reunion/posts');
        }

        if ($user->can(Access::PERMISSION_MANAGE_FORUMS)) {
            $subnav[] = new NavItem()->label(t('Forums', category: 'reunion'))->href('reunion/forums');
        }

        if ($isModerator || $user->can(Access::PERMISSION_MANAGE_MEMBERS)) {
            $subnav[] = new NavItem()->label(t('Members', category: 'reunion'))->href('reunion/members');
        }

        if ($isModerator) {
            $subnav[] = new NavItem()->label(t('Reports', category: 'reunion'))->href('reunion/reports');
        }

        if ($user->can(Access::PERMISSION_VIEW_ANALYTICS)) {
            $subnav[] = new NavItem()->label(t('Analytics', category: 'reunion'))->href('reunion/analytics');
        }

        if ($user->admin && Cms::config()->allowAdminChanges) {
            $subnav[] = new NavItem()->label(t('Settings'))->href('settings/plugins/reunion');
        }

        if ($subnav === []) {
            return null;
        }

        $item->label('Reunion')->href($isModerator ? 'reunion/topics' : 'reunion')->subnav($subnav);

        if ($isModerator) {
            try {
                $held = Post::find()->status(Post::STATE_PENDING)->count() + Topic::find()->status(Topic::STATE_PENDING)->count();

                if ($held > 0) {
                    $item->badgeCount((int) $held);
                }
            } catch (Throwable) {
                // The nav renders before the schema exists during an install.
            }
        }

        return $item;
    }
}
