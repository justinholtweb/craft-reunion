<?php

declare(strict_types=1);

namespace justinholtweb\reunion\services;

use Craft;
use craft\base\Component;
use craft\elements\User;
use justinholtweb\reunion\elements\Post;
use justinholtweb\reunion\elements\Topic;
use justinholtweb\reunion\models\Edition;
use justinholtweb\reunion\models\Forum;
use justinholtweb\reunion\Plugin;

/**
 * The one answer to "may this person do this here".
 *
 * Templates, controllers, the elements' `canView()` and — most importantly — the element queries'
 * `visibleTo()` all ask this class. A forum a user may not read is filtered out *in SQL*, so a
 * site rewriting a template cannot leak it, and the counts and page boundaries never hint at it.
 *
 * Read access inherits: a forum inside a members-only category is members-only whatever it says
 * itself. Moderation inherits the other way: moderating a category moderates everything in it.
 *
 * A `restricted` forum on Lite **fails closed** — moderators and admins only. A lapsed licence
 * must never turn a private forum public.
 */
class Access extends Component
{
    public const PERMISSION_MODERATE_ALL = 'reunion:moderateAll';
    public const PERMISSION_MANAGE_FORUMS = 'reunion:manageForums';
    public const PERMISSION_MANAGE_MEMBERS = 'reunion:manageMembers';
    public const PERMISSION_VIEW_ANALYTICS = 'reunion:viewAnalytics';

    /** @var array<string, int[]> */
    private array $_visibleIds = [];

    /** @var array<string, bool> */
    private array $_moderates = [];

    public function reset(): void
    {
        $this->_visibleIds = [];
        $this->_moderates = [];
    }

    public static function viewPermission(Forum $forum): string
    {
        return 'reunion-viewforum:' . $forum->uid;
    }

    public static function postPermission(Forum $forum): string
    {
        return 'reunion-postinforum:' . $forum->uid;
    }

    public static function moderatePermission(Forum $forum): string
    {
        return 'reunion-moderateforum:' . $forum->uid;
    }

    private function isPro(): bool
    {
        return Plugin::getInstance()->isPro();
    }

    // Reading
    // -------------------------------------------------------------------------

    public function canView(?Forum $forum, ?User $user): bool
    {
        if ($forum === null) {
            return false;
        }

        if ($this->canModerate($forum, $user)) {
            return true;
        }

        if (!$forum->enabled) {
            return false;
        }

        foreach (array_merge($forum->getAncestors(), [$forum]) as $level) {
            if (!$level->enabled || !$this->passesRead($level, $user)) {
                return false;
            }
        }

        return true;
    }

    private function passesRead(Forum $forum, ?User $user): bool
    {
        return match ($forum->readAccess) {
            Forum::READ_PUBLIC => true,
            Forum::READ_MEMBERS => $user !== null,
            Forum::READ_RESTRICTED => $user !== null
                && Edition::allowsRestrictedForums($this->isPro())
                && $user->can(self::viewPermission($forum)),
            default => false,
        };
    }

    /**
     * IDs of the forums this user may read, for `forumId IN (…)` in element queries.
     *
     * @return int[]
     */
    public function visibleForumIds(?User $user): array
    {
        $key = (string)($user?->id ?? 0);

        return $this->_visibleIds[$key] ??= array_values(array_map(
            static fn(Forum $f) => (int)$f->id,
            array_filter(Plugin::getInstance()->forums->getAllForums(), fn(Forum $f) => $this->canView($f, $user)),
        ));
    }

    /** @return int[] forums this user moderates */
    public function moderatedForumIds(?User $user): array
    {
        if ($user === null) {
            return [];
        }

        return array_values(array_map(
            static fn(Forum $f) => (int)$f->id,
            array_filter(Plugin::getInstance()->forums->getAllForums(), fn(Forum $f) => $this->canModerate($f, $user)),
        ));
    }

    public function canViewTopic(Topic $topic, ?User $user): bool
    {
        $forum = $topic->getForum();

        if (!$this->canView($forum, $user)) {
            return false;
        }

        if ($topic->trashed || $topic->isTrashed) {
            return $this->canModerate($forum, $user);
        }

        if ($topic->state === Topic::STATE_LIVE) {
            return true;
        }

        if ($this->canModerate($forum, $user)) {
            return true;
        }

        // The author sees their own held topic, marked as waiting.
        return $topic->state === Topic::STATE_PENDING && $user !== null && $topic->authorId === (int)$user->id;
    }

    public function canViewPost(Post $post, ?User $user): bool
    {
        $topic = $post->getTopic();

        if ($topic === null || !$this->canViewTopic($topic, $user)) {
            return false;
        }

        if ($post->state === Post::STATE_LIVE && !$post->isTrashed && !$post->trashed) {
            return true;
        }

        if ($this->canModerate($topic->getForum(), $user)) {
            return true;
        }

        return $post->state === Post::STATE_PENDING && $user !== null && $post->authorId === (int)$user->id;
    }

    // Writing
    // -------------------------------------------------------------------------

    public function canStartTopic(?Forum $forum, ?User $user): bool
    {
        if ($forum === null || $user === null || $forum->getIsCategory() || !$this->canView($forum, $user)) {
            return false;
        }

        if ($this->canModerate($forum, $user)) {
            return true;
        }

        if ($forum->isClosed || Plugin::getInstance()->members->isBanned($user)) {
            return false;
        }

        return match ($forum->postAccess) {
            Forum::POST_MEMBERS => true,
            Forum::POST_MODERATORS => false,
            Forum::POST_RESTRICTED => Edition::allowsRestrictedForums($this->isPro()) && $user->can(self::postPermission($forum)),
            default => false,
        };
    }

    /**
     * Replying. An announcements forum (`moderators`) still takes replies — only starting topics
     * is reserved — while a restricted one needs the permission for both.
     */
    public function canReply(Topic $topic, ?User $user): bool
    {
        $forum = $topic->getForum();

        if ($forum === null || $user === null || !$this->canViewTopic($topic, $user)) {
            return false;
        }

        if ($this->canModerate($forum, $user)) {
            return !$topic->isTrashed;
        }

        if ($topic->isClosed || $forum->isClosed || $topic->state !== Topic::STATE_LIVE || $topic->isTrashed) {
            return false;
        }

        if (Plugin::getInstance()->members->isBanned($user)) {
            return false;
        }

        return match ($forum->postAccess) {
            Forum::POST_RESTRICTED => Edition::allowsRestrictedForums($this->isPro()) && $user->can(self::postPermission($forum)),
            default => true,
        };
    }

    /**
     * Editing a post: moderators always; the author within the edit window, while they can still
     * reply there (a closed topic freezes its posts for everyone but moderators).
     */
    public function canEditPost(Post $post, ?User $user): bool
    {
        $topic = $post->getTopic();

        if ($topic === null || $user === null) {
            return false;
        }

        if ($this->canModerate($topic->getForum(), $user)) {
            return true;
        }

        if ($post->authorId !== (int)$user->id || Plugin::getInstance()->members->isBanned($user)) {
            return false;
        }

        if ($topic->isClosed || $topic->getForum()?->isClosed) {
            return false;
        }

        return $this->withinEditWindow($post);
    }

    public function canDeletePost(Post $post, ?User $user): bool
    {
        $topic = $post->getTopic();

        if ($topic === null || $user === null) {
            return false;
        }

        if ($this->canModerate($topic->getForum(), $user)) {
            return true;
        }

        return Plugin::getInstance()->getSettings()->allowAuthorDelete
            && $post->position > 1
            && $post->authorId === (int)$user->id
            && $this->canEditPost($post, $user);
    }

    public function withinEditWindow(Post $post): bool
    {
        $minutes = Plugin::getInstance()->getSettings()->editWindowMinutes;

        if ($minutes <= 0) {
            return true;
        }

        return $post->postedAt !== null && (time() - $post->postedAt->getTimestamp()) <= $minutes * 60;
    }

    // Moderating
    // -------------------------------------------------------------------------

    public function canModerate(?Forum $forum, ?User $user): bool
    {
        if ($forum === null || $user === null) {
            return false;
        }

        $key = $user->id . ':' . $forum->id;

        if (isset($this->_moderates[$key])) {
            return $this->_moderates[$key];
        }

        if ($user->admin || $user->can(self::PERMISSION_MODERATE_ALL)) {
            return $this->_moderates[$key] = true;
        }

        foreach (array_merge([$forum], $forum->getAncestors()) as $level) {
            if ($user->can(self::moderatePermission($level))) {
                return $this->_moderates[$key] = true;
            }
        }

        return $this->_moderates[$key] = false;
    }

    /** Super-sticky (pinned everywhere) is for global moderators only. */
    public function canModerateEverywhere(?User $user): bool
    {
        return $user !== null && ($user->admin || $user->can(self::PERMISSION_MODERATE_ALL));
    }

    /** Whether the user moderates anything at all — for the CP nav and the mod bar. */
    public function isModerator(?User $user): bool
    {
        return $user !== null && ($this->canModerateEverywhere($user) || $this->moderatedForumIds($user) !== []);
    }
}
