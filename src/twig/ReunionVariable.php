<?php

declare(strict_types=1);

namespace justinholtweb\reunion\twig;

use Craft;
use craft\elements\User;
use craft\helpers\Html;
use craft\helpers\Template;
use craft\helpers\UrlHelper;
use justinholtweb\reunion\elements\db\PostQuery;
use justinholtweb\reunion\elements\db\TopicQuery;
use justinholtweb\reunion\elements\Post;
use justinholtweb\reunion\elements\Topic;
use justinholtweb\reunion\helpers\Templates;
use justinholtweb\reunion\models\Forum;
use justinholtweb\reunion\models\Settings;
use justinholtweb\reunion\Plugin;
use justinholtweb\reunion\web\assets\site\SiteAsset;
use Twig\Markup;

/**
 * `craft.reunion` — the Twig API.
 *
 * Every query it hands out is already gated to the current user with `visibleTo()`, so a template
 * built on it cannot show a private forum's topics even by accident. Call `.visibleTo(null)` on a
 * query only if you mean "as a guest would see it".
 */
class ReunionVariable
{
    private function plugin(): Plugin
    {
        return Plugin::getInstance();
    }

    private function me(): ?User
    {
        return Craft::$app->getUser()->getIdentity();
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

    /** @return Forum[] top-level forums the current user can see */
    public function forums(): array
    {
        $access = $this->plugin()->access;
        $me = $this->me();

        return array_values(array_filter($this->plugin()->forums->getRootForums(), static fn(Forum $f) => $access->canView($f, $me)));
    }

    /** @return Forum[] every forum the current user can see, in tree order */
    public function allForums(): array
    {
        $access = $this->plugin()->access;
        $me = $this->me();

        return array_values(array_filter($this->plugin()->forums->getAllForums(), static fn(Forum $f) => $access->canView($f, $me)));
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
        Craft::configure($query, $criteria);

        return $query;
    }

    /** @param array<string, mixed> $criteria */
    public function posts(array $criteria = []): PostQuery
    {
        $query = Post::find()->visibleTo($this->me());
        Craft::configure($query, $criteria);

        return $query;
    }

    /** @return Topic[] */
    public function latestTopics(int $limit = 5): array
    {
        return Topic::find()->visibleTo($this->me())->status(Topic::STATE_LIVE)->orderBy(['reunion_topics.lastPostAt' => SORT_DESC])->limit($limit)->all();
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

        return $members->getRow((int)$user->id) + ['trust' => $members->trustLevel($user), 'banned' => $members->isBanned($user)];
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
    public function render(string $name, array $variables = []): Markup
    {
        return Templates::markup($name, $variables);
    }

    /** The bot-check fields every posting form needs. */
    public function formFields(): Markup
    {
        return $this->plugin()->spam->formFields();
    }

    /** Register the default stylesheet and the small enhancement script. */
    public function registerAssets(): void
    {
        Craft::$app->getView()->registerAssetBundle(SiteAsset::class);
    }

    public function avatar(?User $user, int $size = 40): Markup
    {
        if ($user === null) {
            return Template::raw(Html::tag('span', '?', ['class' => 'reunion-avatar reunion-avatar--initials', 'aria-hidden' => 'true']));
        }

        $integrations = $this->plugin()->integrations;
        $url = $integrations->avatarUrl($user, $size * 2);

        if ($url !== null) {
            return Template::raw(Html::img($url, ['class' => 'reunion-avatar', 'width' => $size, 'height' => $size, 'alt' => '', 'loading' => 'lazy']));
        }

        return Template::raw(Html::tag('span', Html::encode($integrations->initials($user)), ['class' => 'reunion-avatar reunion-avatar--initials', 'aria-hidden' => 'true']));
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

        return UrlHelper::siteUrl(trim($base . '/' . ltrim($path, '/'), '/'), $params);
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
        return \justinholtweb\reunion\services\Reports::reasons();
    }

    public function trustLabel(int $level): string
    {
        return match ($level) {
            0 => Craft::t('reunion', 'New'),
            1 => Craft::t('reunion', 'Member'),
            2 => Craft::t('reunion', 'Regular'),
            default => Craft::t('reunion', 'Leader'),
        };
    }
}
