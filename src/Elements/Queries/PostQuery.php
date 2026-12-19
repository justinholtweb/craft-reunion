<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Elements\Queries;

use Closure;
use CraftCms\Cms\Element\Enums\ElementQueryParamType;
use CraftCms\Cms\Element\Queries\Attributes\ElementQueryParam;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Database\Query\Builder;
use JustinHoltWeb\Reunion\Elements\Post;
use JustinHoltWeb\Reunion\Elements\Topic;
use JustinHoltWeb\Reunion\Reunion;
use JustinHoltWeb\Reunion\Support\Table;
use Override;

/**
 * Post queries. `visibleTo()` applies the same gate as {@see TopicQuery} — to the post *and* to
 * the topic it belongs to, so a reply in a held or trashed topic is as invisible as the topic.
 *
 * @extends ElementQuery<Post>
 */
class PostQuery extends ElementQuery
{
    #[Override]
    protected string $table = 'reunion_posts';

    public mixed $topicId = null;

    public mixed $authorId = null;

    public mixed $position = null;

    public mixed $forumId = null;

    public mixed $postedAfter = null;

    public mixed $visibleTo = null;

    /** @param array<string, mixed> $config */
    public function __construct(array $config = [])
    {
        parent::__construct(Post::class, $config);

        $this->query->addSelect([
            'reunion_posts.topicId as topicId',
            'reunion_posts.authorId as authorId',
            'reunion_posts.position as position',
            'reunion_posts.state as state',
            'reunion_posts.isTrashed as isTrashed',
            'reunion_posts.source as source',
            'reunion_posts.bodyHtml as bodyHtml',
            'reunion_posts.purifierVersion as purifierVersion',
            'reunion_posts.ipHash as ipHash',
            'reunion_posts.postedAt as postedAt',
            'reunion_posts.editedAt as editedAt',
            'reunion_posts.editorId as editorId',
            'reunion_posts.editCount as editCount',
            'reunion_posts.reactionCount as reactionCount',
        ]);

        $this->beforeQuery(static function (self $query): void {
            foreach (['topicId', 'authorId', 'position'] as $param) {
                if ($query->$param !== null) {
                    $query->whereNumericParam('reunion_posts.'.$param, $query->$param);
                }
            }

            if ($query->postedAfter !== null) {
                $query->whereDateParam('reunion_posts.postedAt', $query->postedAfter, '>=');
            }

            $cpScope = TopicQuery::cpScopedForumIds();

            if ($query->forumId !== null || $query->visibleTo !== null || $cpScope !== null) {
                $query->query->join(Table::TOPICS.' as reunion_ptopics', 'reunion_ptopics.id', '=', 'reunion_posts.topicId');
            }

            if ($query->forumId !== null) {
                $query->whereNumericParam('reunion_ptopics.forumId', $query->forumId);
            }

            if ($query->visibleTo !== null) {
                $query->applyVisibility(TopicQuery::resolveUser($query->visibleTo));
            }

            if ($cpScope !== null) {
                $cpScope === [] ? $query->whereRaw('1 = 0') : $query->whereIn('reunion_ptopics.forumId', $cpScope);
            }
        });
    }

    #[ElementQueryParam(ElementQueryParamType::IntOrInts, 'Narrows the query results to posts in these topics.')]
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

    #[ElementQueryParam(ElementQueryParamType::IntOrInts, 'Narrows the query results to posts by these users.')]
    public function authorId(mixed $value): static
    {
        $this->authorId = $value;

        return $this;
    }

    #[ElementQueryParam(ElementQueryParamType::IntOrInts, 'Narrows the query results by position in the topic (1 is the opening post).')]
    public function position(mixed $value): static
    {
        $this->position = $value;

        return $this;
    }

    #[ElementQueryParam(ElementQueryParamType::IntOrInts, 'Narrows the query results to posts in topics in these forums.')]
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

    /** The access gate: only what this user (or a guest, for null) may see. */
    public function visibleTo(mixed $user): static
    {
        $this->visibleTo = $user ?? false;
        $this->status = null;

        return $this;
    }

    /** Reading order within a topic. */
    public function threadOrder(): static
    {
        $this->query->reorder();
        $this->orderBy('reunion_posts.position', 'asc');

        return $this;
    }

    /** @return Closure(Builder): Builder */
    #[Override]
    protected function statusCondition(string $status): Closure
    {
        return match (strtolower($status)) {
            Post::STATE_LIVE, 'enabled' => fn (Builder $q) => $q->where('reunion_posts.state', Post::STATE_LIVE),
            Post::STATE_PENDING => fn (Builder $q) => $q->where('reunion_posts.state', Post::STATE_PENDING),
            Post::STATE_SPAM => fn (Builder $q) => $q->where('reunion_posts.state', Post::STATE_SPAM),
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

        $this->whereIn('reunion_ptopics.forumId', $visible)
            ->where('reunion_ptopics.isTrashed', false)
            ->where('reunion_posts.isTrashed', false);

        foreach (['reunion_ptopics', 'reunion_posts'] as $alias) {
            $this->where(static function (Builder $gate) use ($alias, $moderated, $user): void {
                $gate->where($alias.'.state', Post::STATE_LIVE);

                if ($moderated !== []) {
                    $gate->orWhereIn('reunion_ptopics.forumId', $moderated);
                }

                if ($user !== null) {
                    $gate->orWhere(static fn (Builder $own) => $own
                        ->where($alias.'.state', Post::STATE_PENDING)
                        ->where($alias.'.authorId', $user->id));
                }
            });
        }
    }
}
