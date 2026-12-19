<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Elements;

use CraftCms\Cms\Database\Table as CraftTable;
use CraftCms\Cms\Element\Actions\Delete;
use CraftCms\Cms\Element\Actions\Restore;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Shared\Enums\Color;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use CraftCms\RulesetValidation\Attributes\Ruleset;
use DateTime;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use JustinHoltWeb\Reunion\Elements\Actions\SetClosed;
use JustinHoltWeb\Reunion\Elements\Actions\SetState;
use JustinHoltWeb\Reunion\Elements\Queries\TopicQuery;
use JustinHoltWeb\Reunion\Elements\Validation\TopicRules;
use JustinHoltWeb\Reunion\Models\Forum;
use JustinHoltWeb\Reunion\Reunion;
use JustinHoltWeb\Reunion\Services\Counters;
use JustinHoltWeb\Reunion\Support\Table;
use Override;
use Stringable;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\t;

/**
 * A conversation.
 *
 * An element so the control panel index, Craft search, the trash, element queries in templates and
 * `canView()`/`canSave()` are Craft's own. Its opening message is a {@see Post} at position 1 — the
 * topic is the metadata around the conversation, not the first message, so editing, quoting,
 * reporting and purifying have one code path for every message.
 *
 * **Not localized**, no drafts, no revisions: a discussion happens once, in one language.
 *
 * **Counters and pointers are never written from here** after the insert. `postCount`,
 * `lastPosition`, `lastPost*` and `viewCount` belong to {@see Counters},
 * which changes them with SQL arithmetic. Saving a topic to make it sticky would otherwise write
 * back the reply count it loaded a moment earlier and erase every reply that landed since.
 * State and forum changes go through compare-and-set updates for the same reason.
 */
#[Ruleset(TopicRules::class)] // @phpstan-ignore argument.type
class Topic extends Element
{
    public const string STATE_LIVE = 'live';

    public const string STATE_PENDING = 'pending';

    public const string STATE_SPAM = 'spam';

    public const int STICKY_NONE = 0;

    public const int STICKY_FORUM = 1;

    public const int STICKY_GLOBAL = 2;

    public ?int $forumId = null;

    public ?int $authorId = null;

    public string $state = self::STATE_LIVE;

    public bool $isTrashed = false;

    public int $stickiness = self::STICKY_NONE;

    public bool $isClosed = false;

    public int $postCount = 0;

    public int $lastPosition = 0;

    public ?int $lastPostId = null;

    public ?DateTimeInterface $lastPostAt = null;

    public ?int $lastPosterId = null;

    public int $viewCount = 0;

    public ?int $acceptedPostId = null;

    public ?int $mergedIntoId = null;

    public ?DateTimeInterface $postedAt = null;

    private ?string $originalState = null;

    private ?int $originalForumId = null;

    private ?User $author = null;

    private bool $authorLoaded = false;

    /** @var array{row: array<string, mixed>, postIds: list<int>, authors: array<int|string, int|string>}|null captured before a hard delete, when the row is about to cascade away */
    private ?array $dying = null;

    /** @param array<string, mixed>|object $config */
    public function __construct($config = [])
    {
        parent::__construct($config);
        $this->rememberOriginals();
        // Always queue the search index update, never write it inside the save transaction: an
        // inline index write after afterSave() (holding the topic row lock) and one before
        // afterRestore() (not yet holding it) take the locks in opposite orders and deadlock
        // under concurrent posting. Queueing removes one side.
        $this->updateSearchIndexImmediately ??= false;
    }

    private function rememberOriginals(): void
    {
        $this->originalState = $this->state;
        $this->originalForumId = $this->forumId;
    }

    // Identity
    // -------------------------------------------------------------------------

    #[Override]
    public static function displayName(): string
    {
        return t('Topic', category: 'reunion');
    }

    #[Override]
    public static function lowerDisplayName(): string
    {
        return t('topic', category: 'reunion');
    }

    #[Override]
    public static function pluralDisplayName(): string
    {
        return t('Topics', category: 'reunion');
    }

    #[Override]
    public static function pluralLowerDisplayName(): string
    {
        return t('topics', category: 'reunion');
    }

    #[Override]
    public static function refHandle(): ?string
    {
        return 'reunionTopic';
    }

    #[Override]
    public static function hasTitles(): bool
    {
        return true;
    }

    #[Override]
    public static function hasUris(): bool
    {
        return false;
    }

    #[Override]
    public static function isLocalized(): bool
    {
        return false;
    }

    #[Override]
    public static function hasDrafts(): bool
    {
        return false;
    }

    #[Override]
    public static function hasStatuses(): bool
    {
        return true;
    }

    /** @return array<string, array{label: string, color?: Color}> */
    #[Override]
    public static function statuses(): array
    {
        return [
            self::STATE_LIVE => ['label' => t('Live', category: 'reunion'), 'color' => Color::Green],
            self::STATE_PENDING => ['label' => t('Awaiting review', category: 'reunion'), 'color' => Color::Orange],
            self::STATE_SPAM => ['label' => t('Spam', category: 'reunion'), 'color' => Color::Red],
        ];
    }

    #[Override]
    public function getStatus(): ?string
    {
        return $this->state;
    }

    #[Override]
    public static function find(): TopicQuery
    {
        return new TopicQuery;
    }

    // Relations
    // -------------------------------------------------------------------------

    public function getForum(): ?Forum
    {
        return Reunion::getInstance()->forums->getForumById($this->forumId);
    }

    public function getAuthor(): ?User
    {
        if (! $this->authorLoaded) {
            $this->authorLoaded = true;
            $this->author = $this->authorId !== null ? Users::getUserById($this->authorId) : null;
        }

        return $this->author;
    }

    public function setAuthor(?User $author): void
    {
        $this->author = $author;
        $this->authorLoaded = true;
    }

    public function getAuthorName(): string
    {
        return $this->getAuthor()?->getFriendlyName() ?? t('Former member', category: 'reunion');
    }

    public function getFirstPost(): ?Post
    {
        return Post::find()->topicId($this->id)->position(1)->status(null)->one();
    }

    public function getLastPost(): ?Post
    {
        return $this->lastPostId !== null ? Post::find()->id($this->lastPostId)->status(null)->one() : null;
    }

    public function getLastPoster(): ?User
    {
        return $this->lastPosterId !== null ? Users::getUserById($this->lastPosterId) : null;
    }

    public function getAcceptedPost(): ?Post
    {
        return $this->acceptedPostId !== null ? Post::find()->id($this->acceptedPostId)->status(null)->one() : null;
    }

    /** Replies, i.e. live posts other than the opening one. */
    public function getReplyCount(): int
    {
        return max(0, $this->postCount - 1);
    }

    public function getIsSticky(): bool
    {
        return $this->stickiness > self::STICKY_NONE;
    }

    public function getIsSolved(): bool
    {
        return $this->acceptedPostId !== null;
    }

    public function getIsLive(): bool
    {
        return $this->state === self::STATE_LIVE && ! $this->isTrashed && ! $this->trashed;
    }

    public function getStateLabel(): string
    {
        return (string) (self::statuses()[$this->state]['label'] ?? $this->state);
    }

    // URLs
    // -------------------------------------------------------------------------

    #[Override]
    public function getUrl(): ?string
    {
        $base = Reunion::getInstance()->getSettings()->getForumPath();

        if ($base === '' || $this->id === null) {
            return null;
        }

        return Url::siteUrl(sprintf('%s/t/%d/%s', $base, $this->id, $this->slug ?: 'topic'));
    }

    /** The URL of the page holding a given position. */
    public function getPageUrl(int $page): ?string
    {
        $url = $this->getUrl();

        return $url === null || $page <= 1 ? $url : Url::urlWithParams($url, ['page' => $page]);
    }

    #[Override]
    protected function cpEditUrl(): ?string
    {
        return $this->id ? cp_url('reunion/topics/'.$this->id) : null;
    }

    #[Override]
    public function getPostEditUrl(): ?string
    {
        return cp_url('reunion/topics');
    }

    // Authorization
    // -------------------------------------------------------------------------

    #[Override]
    public function canView(User $user): bool
    {
        return Reunion::getInstance()->access->canModerate($this->getForum(), $user);
    }

    #[Override]
    public function canSave(User $user): bool
    {
        return Reunion::getInstance()->access->canModerate($this->getForum(), $user);
    }

    #[Override]
    public function canDelete(User $user): bool
    {
        return Reunion::getInstance()->access->canModerate($this->getForum(), $user);
    }

    #[Override]
    public function canDuplicate(User $user): bool
    {
        return false;
    }

    #[Override]
    public function canCreateDrafts(User $user): bool
    {
        return false;
    }

    // Index
    // -------------------------------------------------------------------------

    /** @return list<array<string, mixed>> */
    #[Override]
    protected static function defineSources(string $context): array
    {
        $sources = [[
            'key' => '*',
            'label' => t('All topics', category: 'reunion'),
            'criteria' => [],
            'defaultSort' => ['lastPostAt', 'desc'],
        ]];

        $forums = Reunion::getInstance()->forums->getTopicForums();

        if ($forums !== []) {
            $sources[] = ['heading' => t('Forums', category: 'reunion')];

            foreach ($forums as $forum) {
                $sources[] = [
                    'key' => 'forum:'.$forum->uid,
                    'label' => t((string) $forum->name, category: 'site'),
                    'criteria' => ['forumId' => $forum->id],
                    'defaultSort' => ['lastPostAt', 'desc'],
                ];
            }
        }

        return $sources;
    }

    /** @return list<mixed> */
    #[Override]
    protected static function defineActions(string $source): array
    {
        return [
            ['type' => SetState::class, 'state' => self::STATE_LIVE],
            ['type' => SetState::class, 'state' => self::STATE_PENDING],
            ['type' => SetState::class, 'state' => self::STATE_SPAM],
            ['type' => SetClosed::class, 'closed' => true],
            ['type' => SetClosed::class, 'closed' => false],
            Delete::class,
            Restore::class,
        ];
    }

    /** @return array<int|string, mixed> */
    #[Override]
    protected static function defineSortOptions(): array
    {
        return [
            'title' => t('Title'),
            [
                'label' => t('Last post', category: 'reunion'),
                'orderBy' => 'reunion_topics.lastPostAt',
                'attribute' => 'lastPostAt',
                'defaultDir' => 'desc',
            ],
            [
                'label' => t('Posts', category: 'reunion'),
                'orderBy' => 'reunion_topics.postCount',
                'attribute' => 'postCount',
                'defaultDir' => 'desc',
            ],
            [
                'label' => t('Started', category: 'reunion'),
                'orderBy' => 'reunion_topics.postedAt',
                'attribute' => 'postedAt',
                'defaultDir' => 'desc',
            ],
        ];
    }

    /** @return array<string, array<string, string>> */
    #[Override]
    protected static function defineTableAttributes(): array
    {
        return [
            'forum' => ['label' => t('Forum', category: 'reunion')],
            'author' => ['label' => t('Started by', category: 'reunion')],
            'postCount' => ['label' => t('Posts', category: 'reunion')],
            'lastPostAt' => ['label' => t('Last post', category: 'reunion')],
            'flags' => ['label' => t('Flags', category: 'reunion')],
            'postedAt' => ['label' => t('Started', category: 'reunion')],
            'link' => ['label' => t('Link'), 'icon' => 'world'],
        ];
    }

    /** @return list<string> */
    #[Override]
    protected static function defineDefaultTableAttributes(string $source): array
    {
        return ['forum', 'author', 'postCount', 'lastPostAt', 'flags'];
    }

    #[Override]
    protected function attributeHtml(string $attribute): string|Stringable
    {
        return match ($attribute) {
            'forum' => e((string) $this->getForum()?->name),
            'author' => e($this->getAuthorName()),
            'postCount' => (string) $this->postCount,
            'lastPostAt', 'postedAt' => $this->$attribute ? I18N::getFormatter()->asDateTime($this->$attribute, 'short') : '',
            'flags' => e(implode(', ', array_filter([
                $this->stickiness === self::STICKY_GLOBAL ? t('Pinned everywhere', category: 'reunion') : null,
                $this->stickiness === self::STICKY_FORUM ? t('Sticky', category: 'reunion') : null,
                $this->isClosed ? t('Closed', category: 'reunion') : null,
                $this->acceptedPostId ? t('Solved', category: 'reunion') : null,
            ]))),
            'link' => ($url = $this->getUrl())
                ? new HtmlString(sprintf('<a href="%s" target="_blank" rel="noopener" data-icon="world" title="%s" aria-label="%s"></a>', e($url), e(t('Visit webpage')), e(t('View'))))
                : '',
            default => parent::attributeHtml($attribute),
        };
    }

    // Saving
    // -------------------------------------------------------------------------

    #[Override]
    public function beforeSave(bool $isNew): bool
    {
        if ($this->postedAt === null) {
            $this->postedAt = new DateTime;
        }

        if (! $this->slug || ElementHelper::isTempSlug($this->slug)) {
            $this->slug = ElementHelper::generateSlug((string) $this->title, null, Sites::getPrimarySite()->language);
        }

        if ($this->slug === '') {
            $this->slug = 'topic';
        }

        return parent::beforeSave($isNew);
    }

    #[Override]
    public function afterSave(bool $isNew): void
    {
        $counters = Reunion::getInstance()->counters;

        if ($isNew) {
            DB::table(Table::TOPICS)->insert([
                'id' => $this->id,
                'forumId' => $this->forumId,
                'authorId' => $this->authorId,
                'state' => $this->state,
                'stickiness' => $this->stickiness,
                'isClosed' => $this->isClosed,
                'acceptedPostId' => $this->acceptedPostId,
                'mergedIntoId' => $this->mergedIntoId,
                'postedAt' => Query::prepareDateForDb($this->postedAt),
            ]);

            $counters->topicInserted($this);
        } else {
            DB::table(Table::TOPICS)->where('id', $this->id)->update([
                'stickiness' => $this->stickiness,
                'isClosed' => $this->isClosed,
                'acceptedPostId' => $this->acceptedPostId,
                'mergedIntoId' => $this->mergedIntoId,
            ]);

            if ($this->originalForumId !== null && $this->forumId !== $this->originalForumId) {
                $counters->topicMoved($this, $this->originalForumId, (int) $this->forumId);
            }

            if ($this->originalState !== null && $this->state !== $this->originalState) {
                $counters->topicStateChanged($this, $this->originalState, $this->state);
            }
        }

        $this->rememberOriginals();
        parent::afterSave($isNew);
    }

    #[Override]
    public function beforeDelete(): bool
    {
        if (! parent::beforeDelete()) {
            return false;
        }

        if ($this->hardDelete) {
            // The topics row, and with it every posts row, is about to cascade away. Capture what
            // the counters need, and the post element IDs that would otherwise be orphaned in
            // `elements` (they aren't reached by the cascade, which only covers our own tables).
            $row = DB::table(Table::TOPICS)->where('id', $this->id)->first();
            $this->dying = $row === null ? null : [
                'row' => (array) $row,
                'postIds' => DB::table(Table::POSTS)->where('topicId', $this->id)->pluck('id')->map(static fn ($id) => (int) $id)->all(),
                'authors' => DB::table(Table::POSTS)
                    ->select(['authorId', DB::raw('COUNT(*) as n')])
                    ->where('topicId', $this->id)
                    ->where('state', Post::STATE_LIVE)
                    ->where('isTrashed', false)
                    ->whereNotNull('authorId')
                    ->groupBy('authorId')
                    ->pluck('n', 'authorId')
                    ->all(),
            ];
        }

        return true;
    }

    #[Override]
    public function afterDelete(): void
    {
        $counters = Reunion::getInstance()->counters;

        if ($this->hardDelete) {
            if ($this->dying !== null) {
                $counters->topicHardDeleted($this->dying['row'], $this->dying['authors']);

                foreach (array_chunk($this->dying['postIds'], 500) as $chunk) {
                    DB::table(CraftTable::ELEMENTS)->whereIn('id', $chunk)->delete();
                    DB::table(CraftTable::SEARCHINDEX)->whereIn('elementId', $chunk)->delete();
                }
            }
        } else {
            $counters->topicTrashed($this);
        }

        parent::afterDelete();
    }

    #[Override]
    public function afterRestore(): void
    {
        Reunion::getInstance()->counters->topicRestored($this);
        parent::afterRestore();
    }
}
