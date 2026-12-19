<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Variables;

use CraftCms\Cms\Auth\Enums\CpAuthPath;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Component\Component;
use CraftCms\Cms\Support\Facades\HtmlStack;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\HtmlString;
use JustinHoltWeb\Reunion\Elements\Post;
use JustinHoltWeb\Reunion\Elements\Queries\PostQuery;
use JustinHoltWeb\Reunion\Elements\Queries\TopicQuery;
use JustinHoltWeb\Reunion\Elements\Topic;
use JustinHoltWeb\Reunion\Models\Forum;
use JustinHoltWeb\Reunion\Models\Settings;
use JustinHoltWeb\Reunion\Reunion;
use JustinHoltWeb\Reunion\Services\Reports;
use JustinHoltWeb\Reunion\Support\Templates;

use function CraftCms\Cms\currentUserElement;
use function CraftCms\Cms\t;

/**
 * `craft.reunion` — the template API, for Twig and Blade alike.
 *
 * Twig reaches it as `craft.reunion.x` (Reunion 5) or the `reunion.x` global; Blade as
 * `$reunion->x()` or `$craft->reunion()->x()`. Every method is a thin door onto the services, so
 * the two engines can't drift.
 *
 * Every query it hands out is already gated to the current user with `visibleTo()`, so a template
 * built on it cannot show a private forum's topics even by accident. Call `.visibleTo(null)` on a
 * query only if you mean "as a guest would see it".
 */
class ReunionVariable
{
    private function plugin(): Reunion
    {
        return Reunion::getInstance();
    }

    private function me(): ?User
    {
        return currentUserElement();
    }

    public function getSettings(): Settings
    {
        return $this->plugin()->getSettings();
    }

    public function isPro(): bool
    {
        return $this->plugin()->isPro();
    }

    public function allows(string $feature): bool
    {
        return $this->plugin()->allows($feature);
    }

    // Forums
    // -------------------------------------------------------------------------

    /** @return list<Forum> top-level forums the current user can see */
    public function forums(): array
    {
        $access = $this->plugin()->access;
        $me = $this->me();

        return array_values(array_filter($this->plugin()->forums->getRootForums(), static fn (Forum $f) => $access->canView($f, $me)));
    }

    /** @return list<Forum> every forum the current user can see, in tree order */
    public function allForums(): array
    {
        $access = $this->plugin()->access;
        $me = $this->me();

        return array_values(array_filter($this->plugin()->forums->getAllForums(), static fn (Forum $f) => $access->canView($f, $me)));
    }

    /** A forum by handle or slug, if the current user can see it. */
    public function forum(string $handleOrSlug): ?Forum
    {
        $forums = $this->plugin()->forums;
        $forum = $forums->getForumByHandle($handleOrSlug) ?? $forums->getForumBySlug($handleOrSlug);

        return $forum !== null && $this->plugin()->access->canView($forum, $this->me()) ? $forum : null;
    }

    // Queries
    // -------------------------------------------------------------------------

    /** @param array<string, mixed> $criteria */
    public function topics(array $criteria = []): TopicQuery
    {
        $query = Topic::find()->visibleTo($this->me());
        Component::configure($query, $criteria);

        return $query;
    }

    /** @param array<string, mixed> $criteria */
    public function posts(array $criteria = []): PostQuery
    {
        $query = Post::find()->visibleTo($this->me());
        Component::configure($query, $criteria);

        return $query;
    }

    /** @return list<Topic> */
    public function latestTopics(int $limit = 5): array
    {
        /** @var list<Topic> */
        return Topic::find()->visibleTo($this->me())->status(Topic::STATE_LIVE)->orderByDesc('reunion_topics.lastPostAt')->limit($limit)->all();
    }

    // The current member
    // -------------------------------------------------------------------------

    /** @return array<string, mixed> counts, trust level, signature, digest */
    public function member(?User $user = null): array
    {
        $user ??= $this->me();

        if ($user === null) {
            return [];
        }

        $members = $this->plugin()->members;

        return $members->getRow((int) $user->id) + ['trust' => $members->trustLevel($user), 'banned' => $members->isBanned($user)];
    }

    public function isBanned(): bool
    {
        return $this->plugin()->members->isBanned($this->me());
    }

    public function canStartTopic(?Forum $forum): bool
    {
        return $this->plugin()->access->canStartTopic($forum, $this->me());
    }

    public function canReply(Topic $topic): bool
    {
        return $this->plugin()->access->canReply($topic, $this->me());
    }

    public function canEdit(Post $post): bool
    {
        return $this->plugin()->access->canEditPost($post, $this->me());
    }

    public function canDelete(Post $post): bool
    {
        return $this->plugin()->access->canDeletePost($post, $this->me());
    }

    public function canModerate(?Forum $forum): bool
    {
        return $this->plugin()->access->canModerate($forum, $this->me());
    }

    public function isModerator(): bool
    {
        return $this->plugin()->access->isModerator($this->me());
    }

    public function isSubscribed(Topic|Forum $target): bool
    {
        $subs = $this->plugin()->subscriptions;

        return $target instanceof Topic ? $subs->isSubscribedToTopic($this->me(), $target) : $subs->isSubscribedToForum($this->me(), $target);
    }

    public function isFavourite(Topic $topic): bool
    {
        return $this->plugin()->subscriptions->isFavourite($this->me(), $topic);
    }

    // Rendering
    // -------------------------------------------------------------------------

    /** Render a shipped template (or the site's override of it). @param array<string, mixed> $variables */
    public function render(string $name, array $variables = []): HtmlString
    {
        return Templates::markup($name, $variables);
    }

    /** The bot-check fields every posting form needs. */
    public function formFields(): HtmlString
    {
        return new HtmlString((string) $this->plugin()->spam->formFields());
    }

    /**
     * Register the default stylesheet and the small enhancement script. They're written where the
     * page layout calls `head()` / `endBody()` (Blade: `@craftHead` / `@craftEndBody`).
     */
    public function registerAssets(): void
    {
        $plugin = $this->plugin();
        $version = '?v='.rawurlencode($plugin->version);

        HtmlStack::cssFile($plugin->asset('site/reunion.css').$version, [], 'reunion-site-css');
        HtmlStack::jsFile($plugin->asset('site/reunion.js').$version, ['defer' => true], 'reunion-site-js');
    }

    public function avatar(?User $user, int $size = 40): HtmlString
    {
        if ($user === null) {
            return new HtmlString(Html::tag('span', '?', ['class' => 'reunion-avatar reunion-avatar--initials', 'aria-hidden' => 'true']));
        }

        $integrations = $this->plugin()->integrations;
        $url = $integrations->avatarUrl($user, $size * 2);

        if ($url !== null) {
            return new HtmlString(sprintf('<img class="reunion-avatar" src="%s" width="%d" height="%d" alt="" loading="lazy">', e($url), $size, $size));
        }

        return new HtmlString(Html::tag('span', e($integrations->initials($user)), ['class' => 'reunion-avatar reunion-avatar--initials', 'aria-hidden' => 'true']));
    }

    public function profileUrl(?User $user): ?string
    {
        return $user !== null ? $this->plugin()->members->profileUrl($user) : null;
    }

    public function memberzProfileUrl(User $user): ?string
    {
        return $this->plugin()->integrations->memberzProfileUrl($user);
    }

    public function canMessage(User $member): bool
    {
        return $this->plugin()->integrations->canMessage($this->me(), $member);
    }

    /** A front-end URL under the forum base. @param array<string, mixed> $params */
    public function url(string $path = '', array $params = []): string
    {
        $base = $this->plugin()->getSettings()->getForumPath();

        return Url::siteUrl(trim($base.'/'.ltrim($path, '/'), '/'), $params);
    }

    /**
     * Where "Sign in" links go: the site's login page, or the control panel's when the site has
     * none (`loginPath` set to `false`) — the same place Craft sends a guest who needs to log in.
     */
    public function loginUrl(): string
    {
        $path = Cms::config()->routing->getLoginPath();

        return is_string($path) ? Url::siteUrl($path) : Url::cpUrl(CpAuthPath::Login->value);
    }

    public function attachmentsAvailable(): bool
    {
        return $this->plugin()->attachments->isAvailable();
    }

    /** @return array<string, string> */
    public function reactionSet(): array
    {
        return $this->plugin()->getSettings()->getReactionSet();
    }

    /** @return array<string, string> */
    public function reportReasons(): array
    {
        return Reports::reasons();
    }

    public function trustLabel(int $level): string
    {
        return match ($level) {
            0 => t('New', category: 'reunion'),
            1 => t('Member', category: 'reunion'),
            2 => t('Regular', category: 'reunion'),
            default => t('Leader', category: 'reunion'),
        };
    }
}
