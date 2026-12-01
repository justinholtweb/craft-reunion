<?php

declare(strict_types=1);

namespace justinholtweb\reunion\elements\db;

use Craft;
use craft\controllers\ElementIndexesController;
use craft\elements\db\ElementQuery;
use craft\elements\User;
use craft\helpers\Db;
use justinholtweb\reunion\elements\Post;
use justinholtweb\reunion\elements\Topic;
use justinholtweb\reunion\Plugin;
use justinholtweb\reunion\records\Table;

/**
 * Post queries. `visibleTo()` applies the same gate as {@see TopicQuery} — to the post *and* to
 * the topic it belongs to, so a reply in a held or trashed topic is as invisible as the topic.
 *
 * @method Post[]|array all($db = null)
 * @method Post|array|null one($db = null)
 */
class PostQuery extends ElementQuery
{
    public mixed $topicId = null;
    public mixed $authorId = null;
    public mixed $position = null;
    public mixed $forumId = null;
    public mixed $postedAfter = null;
    public mixed $visibleTo = null;

    public function topicId(mixed $value): static
    {
        $this->topicId = $value;

        return $this;
    }

    public function topic(mixed $value): static
    {
        $this->topicId = $value instanceof Topic ? $value->id : $value;

        return $this;
    }

    public function authorId(mixed $value): static
    {
        $this->authorId = $value;

        return $this;
    }

    public function position(mixed $value): static
    {
        $this->position = $value;

        return $this;
    }

    public function forumId(mixed $value): static
    {
        $this->forumId = $value;

        return $this;
    }

    public function postedAfter(mixed $value): static
    {
        $this->postedAfter = $value;

        return $this;
    }

    public function visibleTo(mixed $user): static
    {
        $this->visibleTo = $user ?? false;
        $this->status = null;

        return $this;
    }

    /** Reading order within a topic. */
    public function threadOrder(): static
    {
        $this->orderBy = ['reunion_posts.position' => SORT_ASC];

        return $this;
    }

    protected function statusCondition(string $status): mixed
    {
        return match ($status) {
            Post::STATE_LIVE, 'enabled' => ['reunion_posts.state' => Post::STATE_LIVE],
            Post::STATE_PENDING => ['reunion_posts.state' => Post::STATE_PENDING],
            Post::STATE_SPAM => ['reunion_posts.state' => Post::STATE_SPAM],
            default => parent::statusCondition($status),
        };
    }

    protected function beforePrepare(): bool
    {
        $this->joinElementTable('reunion_posts');

        $this->query->addSelect([
            'reunion_posts.topicId',
            'reunion_posts.authorId',
            'reunion_posts.position',
            'reunion_posts.state',
            'reunion_posts.isTrashed',
            'reunion_posts.source',
            'reunion_posts.bodyHtml',
            'reunion_posts.purifierVersion',
            'reunion_posts.ipHash',
            'reunion_posts.postedAt',
            'reunion_posts.editedAt',
            'reunion_posts.editorId',
            'reunion_posts.editCount',
            'reunion_posts.reactionCount',
        ]);

        foreach (['topicId', 'authorId', 'position'] as $param) {
            if ($this->$param !== null) {
                $this->subQuery->andWhere(Db::parseNumericParam('reunion_posts.' . $param, $this->$param));
            }
        }

        if ($this->postedAfter !== null) {
            $this->subQuery->andWhere(Db::parseDateParam('reunion_posts.postedAt', $this->postedAfter, '>='));
        }

        $needsTopic = $this->forumId !== null || $this->visibleTo !== null || Craft::$app->controller instanceof ElementIndexesController;

        if ($needsTopic) {
            $this->subQuery->innerJoin(['reunion_ptopics' => Table::TOPICS], '[[reunion_ptopics.id]] = [[reunion_posts.topicId]]');
        }

        if ($this->forumId !== null) {
            $this->subQuery->andWhere(Db::parseNumericParam('reunion_ptopics.forumId', $this->forumId));
        }

        if ($this->visibleTo !== null) {
            $this->applyVisibility(TopicQuery::resolveUser($this->visibleTo));
        }

        $this->applyCpScope();

        return parent::beforePrepare();
    }

    private function applyVisibility(?User $user): void
    {
        $access = Plugin::getInstance()->access;
        $visible = $access->visibleForumIds($user);
        $moderated = $access->moderatedForumIds($user);

        if ($visible === []) {
            $this->subQuery->andWhere('0 = 1');

            return;
        }

        $this->subQuery->andWhere([
            'reunion_ptopics.forumId' => $visible,
            'reunion_ptopics.isTrashed' => false,
            'reunion_posts.isTrashed' => false,
        ]);

        foreach (['reunion_ptopics', 'reunion_posts'] as $alias) {
            $gate = ['or', [$alias . '.state' => Post::STATE_LIVE]];

            if ($moderated !== []) {
                $gate[] = ['reunion_ptopics.forumId' => $moderated];
            }

            if ($user !== null) {
                $gate[] = [$alias . '.state' => Post::STATE_PENDING, $alias . '.authorId' => $user->id];
            }

            $this->subQuery->andWhere($gate);
        }
    }

    private function applyCpScope(): void
    {
        if (!Craft::$app->controller instanceof ElementIndexesController) {
            return;
        }

        $user = Craft::$app->getUser()->getIdentity();
        $access = Plugin::getInstance()->access;

        if ($user === null || $access->canModerateEverywhere($user)) {
            return;
        }

        $ids = $access->moderatedForumIds($user);
        $this->subQuery->andWhere($ids === [] ? '0 = 1' : ['reunion_ptopics.forumId' => $ids]);
    }
}
