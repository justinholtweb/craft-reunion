<?php

declare(strict_types=1);

namespace justinholtweb\reunion\elements\db;

use Craft;
use craft\controllers\ElementIndexesController;
use craft\elements\db\ElementQuery;
use craft\elements\User;
use craft\helpers\Db;
use justinholtweb\reunion\elements\Topic;
use justinholtweb\reunion\models\Forum;
use justinholtweb\reunion\Plugin;

/**
 * Topic queries.
 *
 * `visibleTo($user)` is the access gate, applied in SQL: forums the user cannot read are excluded,
 * held and spam topics are excluded unless the user moderates the forum (or, for a held topic,
 * wrote it). It also lifts the default `live` status so moderators see what is waiting.
 *
 * Every param is typed `mixed` — Craft assigns element-index source criteria straight to public
 * properties, and a narrower type takes the whole index down.
 *
 * @method Topic[]|array all($db = null)
 * @method Topic|array|null one($db = null)
 */
class TopicQuery extends ElementQuery
{
    public mixed $forumId = null;
    public mixed $authorId = null;
    public mixed $stickiness = null;
    public mixed $isClosed = null;
    public mixed $solved = null;
    public mixed $unanswered = null;
    public mixed $postedAfter = null;
    public mixed $activeAfter = null;

    /** @var mixed A User, a user ID, or 0 / false for a guest. Null = no gate. */
    public mixed $visibleTo = null;

    public function forumId(mixed $value): static
    {
        $this->forumId = $value;

        return $this;
    }

    /** A Forum, a handle, or an ID. */
    public function forum(mixed $value): static
    {
        if ($value instanceof Forum) {
            $this->forumId = $value->id;
        } elseif (is_string($value) && !is_numeric($value)) {
            $this->forumId = Plugin::getInstance()->forums->getForumByHandle($value)?->id ?? 0;
        } else {
            $this->forumId = $value;
        }

        return $this;
    }

    public function authorId(mixed $value): static
    {
        $this->authorId = $value;

        return $this;
    }

    public function stickiness(mixed $value): static
    {
        $this->stickiness = $value;

        return $this;
    }

    public function isClosed(mixed $value = true): static
    {
        $this->isClosed = $value;

        return $this;
    }

    public function solved(mixed $value = true): static
    {
        $this->solved = $value;

        return $this;
    }

    /** Topics nobody has replied to yet. */
    public function unanswered(mixed $value = true): static
    {
        $this->unanswered = $value;

        return $this;
    }

    public function postedAfter(mixed $value): static
    {
        $this->postedAfter = $value;

        return $this;
    }

    public function activeAfter(mixed $value): static
    {
        $this->activeAfter = $value;

        return $this;
    }

    public function visibleTo(mixed $user): static
    {
        $this->visibleTo = $user ?? false;
        $this->status = null;

        return $this;
    }

    /** Stickies first, then most recently active — the forum page order. */
    public function forumOrder(): static
    {
        $this->orderBy = [
            'reunion_topics.stickiness' => SORT_DESC,
            'reunion_topics.lastPostAt' => SORT_DESC,
            'elements.id' => SORT_DESC,
        ];

        return $this;
    }

    protected function statusCondition(string $status): mixed
    {
        return match ($status) {
            Topic::STATE_LIVE, 'enabled' => ['reunion_topics.state' => Topic::STATE_LIVE],
            Topic::STATE_PENDING => ['reunion_topics.state' => Topic::STATE_PENDING],
            Topic::STATE_SPAM => ['reunion_topics.state' => Topic::STATE_SPAM],
            default => parent::statusCondition($status),
        };
    }

    protected function beforePrepare(): bool
    {
        $this->joinElementTable('reunion_topics');

        $this->query->addSelect([
            'reunion_topics.forumId',
            'reunion_topics.authorId',
            'reunion_topics.state',
            'reunion_topics.isTrashed',
            'reunion_topics.stickiness',
            'reunion_topics.isClosed',
            'reunion_topics.postCount',
            'reunion_topics.lastPosition',
            'reunion_topics.lastPostId',
            'reunion_topics.lastPostAt',
            'reunion_topics.lastPosterId',
            'reunion_topics.viewCount',
            'reunion_topics.acceptedPostId',
            'reunion_topics.mergedIntoId',
            'reunion_topics.postedAt',
        ]);

        foreach (['forumId', 'authorId', 'stickiness'] as $param) {
            if ($this->$param !== null) {
                $this->subQuery->andWhere(Db::parseNumericParam('reunion_topics.' . $param, $this->$param));
            }
        }

        if ($this->isClosed !== null) {
            $this->subQuery->andWhere(['reunion_topics.isClosed' => (bool)$this->isClosed]);
        }

        if ($this->solved !== null) {
            $this->subQuery->andWhere($this->solved ? ['not', ['reunion_topics.acceptedPostId' => null]] : ['reunion_topics.acceptedPostId' => null]);
        }

        if ($this->unanswered) {
            $this->subQuery->andWhere(['<=', 'reunion_topics.postCount', 1]);
        }

        if ($this->postedAfter !== null) {
            $this->subQuery->andWhere(Db::parseDateParam('reunion_topics.postedAt', $this->postedAfter, '>='));
        }

        if ($this->activeAfter !== null) {
            $this->subQuery->andWhere(Db::parseDateParam('reunion_topics.lastPostAt', $this->activeAfter, '>='));
        }

        if ($this->visibleTo !== null) {
            $this->applyVisibility(self::resolveUser($this->visibleTo));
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

        $this->subQuery->andWhere(['reunion_topics.forumId' => $visible, 'reunion_topics.isTrashed' => false]);

        $stateGate = ['or', ['reunion_topics.state' => Topic::STATE_LIVE]];

        if ($moderated !== []) {
            $stateGate[] = ['reunion_topics.forumId' => $moderated];
        }

        if ($user !== null) {
            $stateGate[] = ['reunion_topics.state' => Topic::STATE_PENDING, 'reunion_topics.authorId' => $user->id];
        }

        $this->subQuery->andWhere($stateGate);
    }

    /**
     * The control panel index shows a forum moderator only the forums they moderate.
     *
     * Enforced here because Craft applies a native source's `criteria` from what the browser posts
     * back, not on the server, so narrowing the sources alone would only hide things in the UI.
     */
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
        $this->subQuery->andWhere($ids === [] ? '0 = 1' : ['reunion_topics.forumId' => $ids]);
    }

    public static function resolveUser(mixed $value): ?User
    {
        if ($value instanceof User) {
            return $value;
        }

        if (is_numeric($value) && (int)$value > 0) {
            return Craft::$app->getUsers()->getUserById((int)$value);
        }

        return null;
    }
}
