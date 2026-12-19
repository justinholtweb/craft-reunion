<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Elements\Queries;

use Closure;
use CraftCms\Cms\Element\Enums\ElementQueryParamType;
use CraftCms\Cms\Element\Queries\Attributes\ElementQueryParam;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Database\Query\Builder;
use JustinHoltWeb\Reunion\Elements\Topic;
use JustinHoltWeb\Reunion\Models\Forum;
use JustinHoltWeb\Reunion\Reunion;
use Override;

use function CraftCms\Cms\currentUserElement;

/**
 * Topic queries.
 *
 * `visibleTo($user)` is the access gate, applied in SQL: forums the user can't read are excluded,
 * held and spam topics are excluded unless the user moderates the forum (or, for a held topic,
 * wrote it). It also lifts the default `live` status so moderators see what is waiting.
 *
 * Every param is typed `mixed` — Craft assigns element-index source criteria straight to public
 * properties, and a narrower type takes the whole index down.
 *
 * @extends ElementQuery<Topic>
 */
class TopicQuery extends ElementQuery
{
    #[Override]
    protected string $table = 'reunion_topics';

    public mixed $forumId = null;

    public mixed $authorId = null;

    public mixed $stickiness = null;

    public mixed $isClosed = null;

    public mixed $solved = null;

    public mixed $unanswered = null;

    public mixed $postedAfter = null;

    public mixed $activeAfter = null;

    /** A User, a user ID, or 0 / false for a guest. Null = no gate. */
    public mixed $visibleTo = null;

    /** @param array<string, mixed> $config */
    public function __construct(array $config = [])
    {
        parent::__construct(Topic::class, $config);

        $this->query->addSelect([
            'reunion_topics.forumId as forumId',
            'reunion_topics.authorId as authorId',
            'reunion_topics.state as state',
            'reunion_topics.isTrashed as isTrashed',
            'reunion_topics.stickiness as stickiness',
            'reunion_topics.isClosed as isClosed',
            'reunion_topics.postCount as postCount',
            'reunion_topics.lastPosition as lastPosition',
            'reunion_topics.lastPostId as lastPostId',
            'reunion_topics.lastPostAt as lastPostAt',
            'reunion_topics.lastPosterId as lastPosterId',
            'reunion_topics.viewCount as viewCount',
            'reunion_topics.acceptedPostId as acceptedPostId',
            'reunion_topics.mergedIntoId as mergedIntoId',
            'reunion_topics.postedAt as postedAt',
        ]);

        $this->beforeQuery(static function (self $query): void {
            foreach (['forumId', 'authorId', 'stickiness'] as $param) {
                if ($query->$param !== null) {
                    $query->whereNumericParam('reunion_topics.'.$param, $query->$param);
                }
            }

            if ($query->isClosed !== null) {
                $query->where('reunion_topics.isClosed', (bool) $query->isClosed);
            }

            if ($query->solved !== null) {
                $query->solved
                    ? $query->whereNotNull('reunion_topics.acceptedPostId')
                    : $query->whereNull('reunion_topics.acceptedPostId');
            }

            if ($query->unanswered) {
                $query->where('reunion_topics.postCount', '<=', 1);
            }

            if ($query->postedAfter !== null) {
                $query->whereDateParam('reunion_topics.postedAt', $query->postedAfter, '>=');
            }

            if ($query->activeAfter !== null) {
                $query->whereDateParam('reunion_topics.lastPostAt', $query->activeAfter, '>=');
            }

            if ($query->visibleTo !== null) {
                $query->applyVisibility(self::resolveUser($query->visibleTo));
            }

            $query->applyCpScope();
        });
    }

    #[ElementQueryParam(ElementQueryParamType::IntOrInts, 'Narrows the query results to topics in these forums.')]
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
        } elseif (is_string($value) && ! is_numeric($value)) {
            $this->forumId = Reunion::getInstance()->forums->getForumByHandle($value)->id ?? 0;
        } else {
            $this->forumId = $value;
        }

        return $this;
    }

    #[ElementQueryParam(ElementQueryParamType::IntOrInts, 'Narrows the query results to topics started by these users.')]
    public function authorId(mixed $value): static
    {
        $this->authorId = $value;

        return $this;
    }

    #[ElementQueryParam(ElementQueryParamType::IntOrInts, 'Narrows the query results by stickiness: 0 none, 1 sticky, 2 pinned everywhere.')]
    public function stickiness(mixed $value): static
    {
        $this->stickiness = $value;

        return $this;
    }

    #[ElementQueryParam(ElementQueryParamType::NullableBoolean, 'Narrows the query results to closed (or open) topics.')]
    public function isClosed(mixed $value = true): static
    {
        $this->isClosed = $value;

        return $this;
    }

    #[ElementQueryParam(ElementQueryParamType::NullableBoolean, 'Narrows the query results to topics with (or without) an accepted answer.')]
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

    /** The access gate: only what this user (or a guest, for null) may see. */
    public function visibleTo(mixed $user): static
    {
        $this->visibleTo = $user ?? false;
        $this->status = null;

        return $this;
    }

    /** Stickies first, then most recently active — the forum page order. */
    public function forumOrder(): static
    {
        $this->query->reorder();
        $this->orderBy('reunion_topics.stickiness', 'desc');
        $this->orderBy('reunion_topics.lastPostAt', 'desc');
        $this->orderBy('elements.id', 'desc');

        return $this;
    }

    /** @return Closure(Builder): Builder */
    #[Override]
    protected function statusCondition(string $status): Closure
    {
        return match (strtolower($status)) {
            Topic::STATE_LIVE, 'enabled' => fn (Builder $q) => $q->where('reunion_topics.state', Topic::STATE_LIVE),
            Topic::STATE_PENDING => fn (Builder $q) => $q->where('reunion_topics.state', Topic::STATE_PENDING),
            Topic::STATE_SPAM => fn (Builder $q) => $q->where('reunion_topics.state', Topic::STATE_SPAM),
            default => parent::statusCondition($status),
        };
    }

    private function applyVisibility(?User $user): void
    {
        $access = Reunion::getInstance()->access;
        $visible = $access->visibleForumIds($user);
        $moderated = $access->moderatedForumIds($user);

        if ($visible === []) {
            $this->whereRaw('1 = 0');

            return;
        }

        $this->whereIn('reunion_topics.forumId', $visible)->where('reunion_topics.isTrashed', false);

        $this->where(static function (Builder $gate) use ($moderated, $user): void {
            $gate->where('reunion_topics.state', Topic::STATE_LIVE);

            if ($moderated !== []) {
                $gate->orWhereIn('reunion_topics.forumId', $moderated);
            }

            if ($user !== null) {
                $gate->orWhere(static fn (Builder $own) => $own
                    ->where('reunion_topics.state', Topic::STATE_PENDING)
                    ->where('reunion_topics.authorId', $user->id));
            }
        });
    }

    /**
     * In the control panel, a forum moderator sees only the forums they moderate — in the index,
     * the element selector and anywhere else the CP queries topics. Enforced in the query because
     * narrowing the sources alone would leave the "All topics" source showing everything.
     */
    private function applyCpScope(): void
    {
        $ids = self::cpScopedForumIds();

        if ($ids !== null) {
            $ids === [] ? $this->whereRaw('1 = 0') : $this->whereIn('reunion_topics.forumId', $ids);
        }
    }

    /**
     * The forum IDs a CP request is limited to, or null when it isn't limited: not a CP request,
     * nobody signed in, or a global moderator.
     *
     * @return list<int>|null
     */
    public static function cpScopedForumIds(): ?array
    {
        if (! app()->bound('request') || ! request()->isCpRequest()) {
            return null;
        }

        $user = currentUserElement();
        $access = Reunion::getInstance()->access;

        if ($user === null || $access->canModerateEverywhere($user)) {
            return null;
        }

        return $access->moderatedForumIds($user);
    }

    public static function resolveUser(mixed $value): ?User
    {
        if ($value instanceof User) {
            return $value;
        }

        if (is_numeric($value) && (int) $value > 0) {
            return Users::getUserById((int) $value);
        }

        return null;
    }
}
