<?php

declare(strict_types=1);

namespace justinholtweb\reunion;

use Craft;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\console\Controller as ConsoleController;
use craft\console\controllers\ResaveController;
use craft\events\DefineConsoleActionsEvent;
use craft\events\RebuildConfigEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterEmailMessagesEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\events\TemplateEvent;
use craft\helpers\Queue;
use craft\helpers\UrlHelper;
use craft\services\Elements;
use craft\services\Gc;
use craft\services\ProjectConfig;
use craft\services\SystemMessages;
use craft\services\UserPermissions;
use craft\web\Application as WebApplication;
use craft\web\twig\variables\CraftVariable;
use craft\web\UrlManager;
use craft\web\View;
use justinholtweb\reunion\elements\Post;
use justinholtweb\reunion\elements\Topic;
use justinholtweb\reunion\jobs\SendDigests;
use justinholtweb\reunion\models\Edition;
use justinholtweb\reunion\models\Settings;
use justinholtweb\reunion\services\Access;
use justinholtweb\reunion\services\Analytics;
use justinholtweb\reunion\services\Attachments;
use justinholtweb\reunion\services\Content;
use justinholtweb\reunion\services\Counters;
use justinholtweb\reunion\services\Digest;
use justinholtweb\reunion\services\Forums;
use justinholtweb\reunion\services\Integrations;
use justinholtweb\reunion\services\Members;
use justinholtweb\reunion\services\Moderation;
use justinholtweb\reunion\services\Notifications;
use justinholtweb\reunion\services\Polls;
use justinholtweb\reunion\services\Posting;
use justinholtweb\reunion\services\Reactions;
use justinholtweb\reunion\services\Reads;
use justinholtweb\reunion\services\Reports;
use justinholtweb\reunion\services\Spam;
use justinholtweb\reunion\services\Subscriptions;
use justinholtweb\reunion\twig\ReunionVariable;
use justinholtweb\reunion\web\assets\cp\CpAsset;
use Throwable;
use yii\base\Event;

/**
 * Reunion — a discussion forum for Craft CMS, in the spirit of bbPress.
 *
 * Forums are project config; topics and posts are Craft elements; members are Craft users; access
 * is Craft's user groups and permissions; notifications are Craft system messages. What the
 * plugin adds is the forum itself and the invariants a forum lives or dies by: counters and
 * last-post pointers that stay right under concurrent posting, a front door that assumes every
 * post is hostile, and an access gate applied in SQL.
 *
 * @property-read Forums $forums
 * @property-read Access $access
 * @property-read Counters $counters
 * @property-read Content $content
 * @property-read Posting $posting
 * @property-read Spam $spam
 * @property-read Members $members
 * @property-read Subscriptions $subscriptions
 * @property-read Reads $reads
 * @property-read Notifications $notifications
 * @property-read Moderation $moderation
 * @property-read Reports $reports
 * @property-read Reactions $reactions
 * @property-read Polls $polls
 * @property-read Attachments $attachments
 * @property-read Digest $digest
 * @property-read Analytics $analytics
 * @property-read Integrations $integrations
 *
 * @method Settings getSettings()
 */
class Plugin extends BasePlugin
{
    public const EDITION_LITE = 'lite';
    public const EDITION_PRO = 'pro';

    public const LOG_CATEGORY = 'reunion';

    public string $schemaVersion = '1.0.1';
    public bool $hasCpSection = true;
    public bool $hasCpSettings = true;

    public static function editions(): array
    {
        return [self::EDITION_LITE, self::EDITION_PRO];
    }

    public static function config(): array
    {
        return [
            'components' => [
                'forums' => Forums::class,
                'access' => Access::class,
                'counters' => Counters::class,
                'content' => Content::class,
                'posting' => Posting::class,
                'spam' => Spam::class,
                'members' => Members::class,
                'subscriptions' => Subscriptions::class,
                'reads' => Reads::class,
                'notifications' => Notifications::class,
                'moderation' => Moderation::class,
                'reports' => Reports::class,
                'reactions' => Reactions::class,
                'polls' => Polls::class,
                'attachments' => Attachments::class,
                'digest' => Digest::class,
                'analytics' => Analytics::class,
                'integrations' => Integrations::class,
            ],
        ];
    }

    public function init(): void
    {
        parent::init();

        $this->registerElementTypes();
        $this->registerProjectConfig();
        $this->registerPermissions();
        $this->registerCpRoutes();
        $this->registerSiteRoutes();
        $this->registerSystemMessages();
        $this->registerTwig();
        $this->registerCpAssets();

        Event::on(Gc::class, Gc::EVENT_RUN, [$this, 'collectGarbage']);

        if (Craft::$app->getRequest()->getIsConsoleRequest()) {
            $this->registerResaveCommands();
        } else {
            $this->registerDigestFallback();
        }
    }

    public function isPro(): bool
    {
        return $this->is(self::EDITION_PRO, '>=');
    }

    /** Whether a Pro feature is available, by the name of its {@see Edition} method. */
    public function allows(string $feature): bool
    {
        $method = 'allows' . ucfirst($feature);

        return method_exists(Edition::class, $method) ? Edition::$method($this->isPro()) : $this->isPro();
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    /** Settings live on Reunion's own screen. Not `settings/plugins/reunion`, which would loop. */
    public function getSettingsResponse(): mixed
    {
        return Craft::$app->getResponse()->redirect(UrlHelper::cpUrl('reunion/settings'));
    }

    protected function afterInstall(): void
    {
        parent::afterInstall();

        if (Craft::$app->getProjectConfig()->getIsApplyingExternalChanges()) {
            return;
        }

        // One category and one forum, so the front end shows something on day one.
        if ($this->forums->getAllForums() === []) {
            $category = new models\Forum(['name' => 'Community', 'handle' => 'community', 'slug' => 'community', 'type' => models\Forum::TYPE_CATEGORY]);

            if ($this->forums->saveForum($category)) {
                $this->forums->saveForum(new models\Forum([
                    'name' => 'General discussion',
                    'handle' => 'general',
                    'slug' => 'general',
                    'description' => 'Introduce yourself and talk about anything.',
                    'parentId' => $category->id,
                    'parentUid' => $category->uid,
                ]));
            }
        }
    }

    /**
     * Uninstalling drops the tables; this takes the forums' project config with them, or a
     * reinstall would come back with YAML describing forums whose rows never return.
     */
    protected function afterUninstall(): void
    {
        parent::afterUninstall();

        if (!Craft::$app->getProjectConfig()->getIsApplyingExternalChanges()) {
            Craft::$app->getProjectConfig()->remove('reunion', 'Remove the Reunion configuration');
        }
    }

    // Registration
    // -------------------------------------------------------------------------

    private function registerElementTypes(): void
    {
        Event::on(Elements::class, Elements::EVENT_REGISTER_ELEMENT_TYPES, static function(RegisterComponentTypesEvent $event) {
            $event->types[] = Topic::class;
            $event->types[] = Post::class;
        });
    }

    private function registerProjectConfig(): void
    {
        Craft::$app->getProjectConfig()
            ->onAdd(Forums::CONFIG_KEY . '.{uid}', [$this->forums, 'handleChangedForum'])
            ->onUpdate(Forums::CONFIG_KEY . '.{uid}', [$this->forums, 'handleChangedForum'])
            ->onRemove(Forums::CONFIG_KEY . '.{uid}', [$this->forums, 'handleDeletedForum']);

        Event::on(ProjectConfig::class, ProjectConfig::EVENT_REBUILD, function(RebuildConfigEvent $event) {
            $event->config['reunion']['forums'] = $this->forums->rebuildProjectConfig();
        });
    }

    /**
     * Registered on every request, never only in the CP: Craft drops unknown permission names when
     * it saves a group, so a console `project-config/apply` would otherwise strip them.
     *
     * Per-forum permissions are **not** nested under an "every forum" permission — Craft silently
     * drops a nested permission whose parent is not granted, so they could never be given alone.
     * Posting nests under viewing (an action under its item), which is safe.
     */
    private function registerPermissions(): void
    {
        Event::on(UserPermissions::class, UserPermissions::EVENT_REGISTER_PERMISSIONS, function(RegisterUserPermissionsEvent $event) {
            $permissions = [
                Access::PERMISSION_MODERATE_ALL => ['label' => Craft::t('reunion', 'Moderate every forum')],
                Access::PERMISSION_MANAGE_FORUMS => ['label' => Craft::t('reunion', 'Manage forums')],
                Access::PERMISSION_MANAGE_MEMBERS => ['label' => Craft::t('reunion', 'Manage members and bans')],
                Access::PERMISSION_VIEW_ANALYTICS => ['label' => Craft::t('reunion', 'View forum analytics')],
            ];

            try {
                foreach ($this->forums->getAllForums() as $forum) {
                    $permissions[Access::moderatePermission($forum)] = [
                        'label' => Craft::t('reunion', 'Moderate “{name}”', ['name' => $forum->name]),
                    ];
                    $permissions[Access::viewPermission($forum)] = [
                        'label' => Craft::t('reunion', 'Read “{name}” when it is restricted', ['name' => $forum->name]),
                        'nested' => [
                            Access::postPermission($forum) => [
                                'label' => Craft::t('reunion', 'Post in “{name}” when posting is restricted', ['name' => $forum->name]),
                            ],
                        ],
                    ];
                }
            } catch (Throwable) {
                // Before the tables exist.
            }

            $event->permissions[] = [
                'heading' => Craft::t('reunion', 'Reunion'),
                'permissions' => $permissions,
            ];
        });
    }

    private function registerCpRoutes(): void
    {
        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, static function(RegisterUrlRulesEvent $event) {
            $event->rules['reunion'] = 'reunion/cp/topics';
            $event->rules['reunion/topics'] = 'reunion/cp/topics';
            $event->rules['reunion/topics/<topicId:\d+>'] = 'reunion/cp/topic';
            $event->rules['reunion/posts'] = 'reunion/cp/posts';
            $event->rules['reunion/forums'] = 'reunion/forums/index';
            $event->rules['reunion/forums/new'] = 'reunion/forums/edit';
            $event->rules['reunion/forums/<forumId:\d+>'] = 'reunion/forums/edit';
            $event->rules['reunion/members'] = 'reunion/cp/members';
            $event->rules['reunion/reports'] = 'reunion/cp/reports';
            $event->rules['reunion/analytics'] = 'reunion/cp/analytics';
            $event->rules['reunion/settings'] = 'reunion/settings/edit';
        });
    }

    /**
     * The front end. Single-letter prefixes (`f/`, `t/`, `u/`) mean no forum slug can collide with
     * a topic or profile URL, whatever somebody names a forum.
     */
    private function registerSiteRoutes(): void
    {
        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_SITE_URL_RULES, function(RegisterUrlRulesEvent $event) {
            $base = $this->getSettings()->getForumPath();

            if ($base === '') {
                return;
            }

            $event->rules[$base] = 'reunion/forum/index';
            $event->rules[$base . '/f/<slug:[a-z0-9\-]+>'] = 'reunion/forum/forum';
            $event->rules[$base . '/t/<topicId:\d+>'] = 'reunion/forum/topic';
            $event->rules[$base . '/t/<topicId:\d+>/<slug:[^\/]*>'] = 'reunion/forum/topic';
            $event->rules[$base . '/post/<postId:\d+>'] = 'reunion/forum/post';
            $event->rules[$base . '/u/<username:[^\/]+>'] = 'reunion/forum/profile';
            $event->rules[$base . '/search'] = 'reunion/forum/search';
            $event->rules[$base . '/new'] = 'reunion/forum/new';
            $event->rules[$base . '/edit/<postId:\d+>'] = 'reunion/forum/edit';
            $event->rules[$base . '/unsubscribe'] = 'reunion/forum/unsubscribe';
        });
    }

    private function registerSystemMessages(): void
    {
        Event::on(SystemMessages::class, SystemMessages::EVENT_REGISTER_MESSAGES, static function(RegisterEmailMessagesEvent $event) {
            foreach (Notifications::systemMessages() as $message) {
                $event->messages[] = $message;
            }
        });
    }

    private function registerTwig(): void
    {
        Event::on(CraftVariable::class, CraftVariable::EVENT_INIT, static function(Event $event) {
            $event->sender->set('reunion', ReunionVariable::class);
        });
    }

    private function registerCpAssets(): void
    {
        if (!Craft::$app->getRequest()->getIsCpRequest()) {
            return;
        }

        Event::on(View::class, View::EVENT_BEFORE_RENDER_PAGE_TEMPLATE, static function(TemplateEvent $event) {
            if (str_starts_with($event->template, 'reunion/')) {
                Craft::$app->getView()->registerAssetBundle(CpAsset::class);
            }
        });
    }

    private function registerResaveCommands(): void
    {
        Event::on(ResaveController::class, ConsoleController::EVENT_DEFINE_ACTIONS, static function(DefineConsoleActionsEvent $event) {
            $event->actions['reunion-topics'] = [
                'helpSummary' => 'Re-saves forum topics.',
                'action' => static function(): int {
                    /** @var ResaveController $controller */
                    $controller = Craft::$app->controller;

                    return $controller->resaveElements(Topic::class);
                },
            ];
            $event->actions['reunion-posts'] = [
                'helpSummary' => 'Re-saves forum posts (re-renders and re-purifies every body).',
                'action' => static function(): int {
                    /** @var ResaveController $controller */
                    $controller = Craft::$app->controller;

                    return $controller->resaveElements(Post::class);
                },
            ];
        });
    }

    /**
     * The digest's fallback trigger for sites with no cron running `reunion/digest/send`: a cache
     * read at the end of a web request, consulted at most hourly, with the work in a queue job.
     */
    private function registerDigestFallback(): void
    {
        Event::on(WebApplication::class, WebApplication::EVENT_AFTER_REQUEST, function() {
            try {
                if (!$this->isPro() || !Craft::$app->getIsInstalled() || Craft::$app->getPlugins()->isPluginUpdatePending($this)) {
                    return;
                }

                $cache = Craft::$app->getCache();

                if ($cache->get('reunion:digest:checked') !== false) {
                    return;
                }

                $cache->set('reunion:digest:checked', time(), 3600);
                Queue::push(new SendDigests());
            } catch (Throwable $e) {
                Craft::warning('Could not check the forum digest schedule: ' . $e->getMessage(), self::LOG_CATEGORY);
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
            Craft::warning('Reunion garbage collection failed: ' . $e->getMessage(), self::LOG_CATEGORY);
        }
    }

    // Control panel
    // -------------------------------------------------------------------------

    public function getCpNavItem(): ?array
    {
        $item = parent::getCpNavItem();

        if ($item === null) {
            return null;
        }

        $user = Craft::$app->getUser()->getIdentity();

        if ($user === null) {
            return null;
        }

        $access = $this->access;
        $isModerator = $access->isModerator($user);
        $subNav = [];

        if ($isModerator) {
            $subNav['topics'] = ['label' => Craft::t('reunion', 'Topics'), 'url' => 'reunion/topics'];
            $subNav['posts'] = ['label' => Craft::t('reunion', 'Posts'), 'url' => 'reunion/posts'];
        }

        if ($user->can(Access::PERMISSION_MANAGE_FORUMS)) {
            $subNav['forums'] = ['label' => Craft::t('reunion', 'Forums'), 'url' => 'reunion/forums'];
        }

        if ($user->can(Access::PERMISSION_MANAGE_MEMBERS) || $isModerator) {
            $subNav['members'] = ['label' => Craft::t('reunion', 'Members'), 'url' => 'reunion/members'];
        }

        if ($isModerator) {
            $subNav['reports'] = ['label' => Craft::t('reunion', 'Reports'), 'url' => 'reunion/reports'];
        }

        if ($user->can(Access::PERMISSION_VIEW_ANALYTICS)) {
            $subNav['analytics'] = ['label' => Craft::t('reunion', 'Analytics'), 'url' => 'reunion/analytics'];
        }

        if ($user->admin && Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            $subNav['settings'] = ['label' => Craft::t('app', 'Settings'), 'url' => 'reunion/settings'];
        }

        if ($subNav === []) {
            return null;
        }

        $item['subnav'] = $subNav;

        if ($isModerator) {
            try {
                $held = (int)Post::find()->status(Post::STATE_PENDING)->count() + (int)Topic::find()->status(Topic::STATE_PENDING)->count();

                if ($held > 0) {
                    $item['badgeCount'] = $held;
                }
            } catch (Throwable) {
                // The nav renders before the schema exists during an install.
            }
        }

        return $item;
    }
}
