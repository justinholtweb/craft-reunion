<?php

declare(strict_types=1);

namespace justinholtweb\reunion\elements;

use Craft;
use craft\base\Element;
use craft\db\Query;
use craft\elements\actions\Delete;
use craft\elements\actions\Restore;
use craft\elements\db\ElementQueryInterface;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use craft\helpers\Html;
use craft\helpers\UrlHelper;
use DateTime;
use justinholtweb\reunion\elements\actions\SetClosed;
use justinholtweb\reunion\elements\actions\SetState;
use justinholtweb\reunion\elements\db\TopicQuery;
use justinholtweb\reunion\models\Forum;
use justinholtweb\reunion\Plugin;
use justinholtweb\reunion\records\Table;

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
 * `lastPosition`, `lastPost*` and `viewCount` belong to {@see \justinholtweb\reunion\services\Counters},
 * which changes them with SQL arithmetic. Saving a topic to make it sticky would otherwise write
 * back the reply count it loaded a moment earlier and erase every reply that landed since.
 * State and forum changes go through compare-and-set updates for the same reason.
 *
 * @property-read Forum|null $forum
 * @property-read User|null $author
 */
class Topic extends Element
{
    public const STATE_LIVE = 'live';
    public const STATE_PENDING = 'pending';
    public const STATE_SPAM = 'spam';

    public const STICKY_NONE = 0;
    public const STICKY_FORUM = 1;
    public const STICKY_GLOBAL = 2;

    public ?int $forumId = null;
    public ?int $authorId = null;
    public string $state = self::STATE_LIVE;
    public bool $isTrashed = false;
    public int $stickiness = self::STICKY_NONE;
    public bool $isClosed = false;
    public int $postCount = 0;
    public int $lastPosition = 0;
    public ?int $lastPostId = null;
    public ?DateTime $lastPostAt = null;
    public ?int $lastPosterId = null;
    public int $viewCount = 0;
    public ?int $acceptedPostId = null;
    public ?int $mergedIntoId = null;
    public ?DateTime $postedAt = null;

    private ?string $_originalState = null;
    private ?int $_originalForumId = null;
    private ?User $_author = null;
    private bool $_authorLoaded = false;

    /** @var array<string, mixed>|null captured before a hard delete, when the row is about to cascade away */
    private ?array $_dying = null;

    public function init(): void
    {
        parent::init();
        $this->rememberOriginals();
        // Always queue the search index update, never write it inside the save transaction.
        // Craft indexes inline on console requests, *after* afterSave() — i.e. after the topic
        // row lock — while a restore indexes inline *before* afterRestore(). Those two orders
        // deadlock against each other under concurrent posting; queueing removes one side.
        $this->updateSearchIndexImmediately ??= false;
    }

    private function rememberOriginals(): void
    {
        $this->_originalState = $this->state;
        $this->_originalForumId = $this->forumId;
    }

    // Identity
    // -------------------------------------------------------------------------

    public static function displayName(): string
    {
        return Craft::t('reunion', 'Topic');
    }

    public static function lowerDisplayName(): string
    {
        return Craft::t('reunion', 'topic');
    }

    public static function pluralDisplayName(): string
    {
        return Craft::t('reunion', 'Topics');
    }

    public static function pluralLowerDisplayName(): string
    {
        return Craft::t('reunion', 'topics');
    }

    public static function refHandle(): ?string
    {
        return 'reunionTopic';
    }

    public static function hasTitles(): bool
    {
        return true;
    }

    public static function hasUris(): bool
    {
        return false;
    }

    public static function isLocalized(): bool
    {
        return false;
    }

    public static function hasDrafts(): bool
    {
        return false;
    }

    public static function hasStatuses(): bool
    {
        return true;
    }

    public static function statuses(): array
    {
        return [
            self::STATE_LIVE => ['label' => Craft::t('reunion', 'Live'), 'color' => 'green'],
            self::STATE_PENDING => ['label' => Craft::t('reunion', 'Awaiting review'), 'color' => 'orange'],
            self::STATE_SPAM => ['label' => Craft::t('reunion', 'Spam'), 'color' => 'red'],
        ];
    }

    public function getStatus(): ?string
    {
        return $this->state;
    }

    /** @return TopicQuery */
    public static function find(): ElementQueryInterface
    {
        return new TopicQuery(static::class);
    }

    public function datetimeAttributes(): array
    {
        return array_merge(parent::datetimeAttributes(), ['lastPostAt', 'postedAt']);
    }

    protected function defineRules(): array
    {
        $rules = parent::defineRules();
        $rules[] = [['forumId'], 'required'];
        $rules[] = [['state'], 'in', 'range' => array_keys(self::statuses())];
        $rules[] = [['stickiness'], 'in', 'range' => [self::STICKY_NONE, self::STICKY_FORUM, self::STICKY_GLOBAL]];

        return $rules;
    }

    // Relations
    // -------------------------------------------------------------------------

    public function getForum(): ?Forum
    {
        return Plugin::getInstance()->forums->getForumById($this->forumId);
    }

    public function getAuthor(): ?User
    {
        if (!$this->_authorLoaded) {
            $this->_authorLoaded = true;
            $this->_author = $this->authorId !== null ? Craft::$app->getUsers()->getUserById($this->authorId) : null;
        }

        return $this->_author;
    }

    public function setAuthor(?User $author): void
    {
        $this->_author = $author;
        $this->_authorLoaded = true;
    }

    public function getAuthorName(): string
    {
        return $this->getAuthor()?->getFriendlyName() ?? Craft::t('reunion', 'Former member');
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
        return $this->lastPosterId !== null ? Craft::$app->getUsers()->getUserById($this->lastPosterId) : null;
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
        return $this->state === self::STATE_LIVE && !$this->isTrashed && !$this->trashed;
    }

    public function getStateLabel(): string
    {
        return (string)(self::statuses()[$this->state]['label'] ?? $this->state);
    }

    // URLs
    // -------------------------------------------------------------------------

    public function getUrl(): ?string
    {
        $base = Plugin::getInstance()->getSettings()->getForumPath();

        if ($base === '' || $this->id === null) {
            return null;
        }

        return UrlHelper::siteUrl(sprintf('%s/t/%d/%s', $base, $this->id, $this->slug ?: 'topic'));
    }

    /** The URL of the page holding a given position. */
    public function getPageUrl(int $page): ?string
    {
        $url = $this->getUrl();

        return $url === null || $page <= 1 ? $url : UrlHelper::urlWithParams($url, ['page' => $page]);
    }

    protected function cpEditUrl(): ?string
    {
        return UrlHelper::cpUrl('reunion/topics/' . $this->id);
    }

    public function getPostEditUrl(): ?string
    {
        return UrlHelper::cpUrl('reunion/topics');
    }

    // Authorization
    // -------------------------------------------------------------------------

    public function canView(User $user): bool
    {
        return parent::canView($user) || Plugin::getInstance()->access->canModerate($this->getForum(), $user);
    }

    public function canSave(User $user): bool
    {
        return parent::canSave($user) || Plugin::getInstance()->access->canModerate($this->getForum(), $user);
    }

    public function canDelete(User $user): bool
    {
        return parent::canDelete($user) || Plugin::getInstance()->access->canModerate($this->getForum(), $user);
    }

    public function canDuplicate(User $user): bool
    {
        return false;
    }

    public function canCreateDrafts(User $user): bool
    {
        return false;
    }

    // Index
    // -------------------------------------------------------------------------

    protected static function defineSources(string $context): array
    {
        $sources = [[
            'key' => '*',
            'label' => Craft::t('reunion', 'All topics'),
            'criteria' => [],
            'defaultSort' => ['lastPostAt', 'desc'],
        ]];

        $forums = Plugin::getInstance()->forums->getTopicForums();

        if ($forums !== []) {
            $sources[] = ['heading' => Craft::t('reunion', 'Forums')];

            foreach ($forums as $forum) {
                $sources[] = [
                    'key' => 'forum:' . $forum->uid,
                    'label' => Craft::t('site', $forum->name),
                    'criteria' => ['forumId' => $forum->id],
                    'defaultSort' => ['lastPostAt', 'desc'],
                ];
            }
        }

        return $sources;
    }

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

    protected static function defineSortOptions(): array
    {
        return [
            'title' => Craft::t('app', 'Title'),
            [
                'label' => Craft::t('reunion', 'Last post'),
                'orderBy' => 'reunion_topics.lastPostAt',
                'attribute' => 'lastPostAt',
                'defaultDir' => 'desc',
            ],
            [
                'label' => Craft::t('reunion', 'Posts'),
                'orderBy' => 'reunion_topics.postCount',
                'attribute' => 'postCount',
                'defaultDir' => 'desc',
            ],
            [
                'label' => Craft::t('reunion', 'Started'),
                'orderBy' => 'reunion_topics.postedAt',
                'attribute' => 'postedAt',
                'defaultDir' => 'desc',
            ],
        ];
    }

    protected static function defineTableAttributes(): array
    {
        return [
            'forum' => ['label' => Craft::t('reunion', 'Forum')],
            'author' => ['label' => Craft::t('reunion', 'Started by')],
            'postCount' => ['label' => Craft::t('reunion', 'Posts')],
            'lastPostAt' => ['label' => Craft::t('reunion', 'Last post')],
            'flags' => ['label' => Craft::t('reunion', 'Flags')],
            'postedAt' => ['label' => Craft::t('reunion', 'Started')],
            'link' => ['label' => Craft::t('app', 'Link'), 'icon' => 'world'],
        ];
    }

    protected static function defineDefaultTableAttributes(string $source): array
    {
        return ['forum', 'author', 'postCount', 'lastPostAt', 'flags'];
    }

    protected function attributeHtml(string $attribute): string
    {
        return match ($attribute) {
            'forum' => Html::encode((string)$this->getForum()?->name),
            'author' => Html::encode($this->getAuthorName()),
            'postCount' => (string)$this->postCount,
            'lastPostAt', 'postedAt' => $this->$attribute ? Craft::$app->getFormatter()->asDatetime($this->$attribute, 'short') : '',
            'flags' => Html::encode(implode(', ', array_filter([
                $this->stickiness === self::STICKY_GLOBAL ? Craft::t('reunion', 'Pinned everywhere') : null,
                $this->stickiness === self::STICKY_FORUM ? Craft::t('reunion', 'Sticky') : null,
                $this->isClosed ? Craft::t('reunion', 'Closed') : null,
                $this->acceptedPostId ? Craft::t('reunion', 'Solved') : null,
            ]))),
            'link' => $this->getUrl() ? Html::a('', $this->getUrl(), ['target' => '_blank', 'data-icon' => 'world', 'title' => Craft::t('app', 'Visit webpage'), 'aria-label' => Craft::t('app', 'View')]) : '',
            default => parent::attributeHtml($attribute),
        };
    }

    // Saving
    // -------------------------------------------------------------------------

    public function beforeSave(bool $isNew): bool
    {
        if ($this->postedAt === null) {
            $this->postedAt = new DateTime();
        }

        if (!$this->slug || ElementHelper::isTempSlug($this->slug)) {
            $this->slug = ElementHelper::generateSlug((string)$this->title, null, Craft::$app->getSites()->getPrimarySite()->language);
        }

        if ($this->slug === '' || $this->slug === null) {
            $this->slug = 'topic';
        }

        return parent::beforeSave($isNew);
    }

    public function afterSave(bool $isNew): void
    {
        $counters = Plugin::getInstance()->counters;

        if ($isNew) {
            Db::insert(Table::TOPICS, [
                'id' => $this->id,
                'forumId' => $this->forumId,
                'authorId' => $this->authorId,
                'state' => $this->state,
                'stickiness' => $this->stickiness,
                'isClosed' => $this->isClosed,
                'acceptedPostId' => $this->acceptedPostId,
                'mergedIntoId' => $this->mergedIntoId,
                'postedAt' => Db::prepareDateForDb($this->postedAt),
            ]);

            $counters->topicInserted($this);
        } else {
            Db::update(Table::TOPICS, [
                'stickiness' => $this->stickiness,
                'isClosed' => $this->isClosed,
                'acceptedPostId' => $this->acceptedPostId,
                'mergedIntoId' => $this->mergedIntoId,
            ], ['id' => $this->id]);

            if ($this->_originalForumId !== null && $this->forumId !== $this->_originalForumId) {
                $counters->topicMoved($this, $this->_originalForumId, (int)$this->forumId);
            }

            if ($this->_originalState !== null && $this->state !== $this->_originalState) {
                $counters->topicStateChanged($this, $this->_originalState, $this->state);
            }
        }

        $this->rememberOriginals();
        parent::afterSave($isNew);
    }

    public function beforeDelete(): bool
    {
        if (!parent::beforeDelete()) {
            return false;
        }

        if ($this->hardDelete) {
            // The topics row, and with it every posts row, is about to cascade away. Capture what
            // the counters need, and the post element IDs that would otherwise be orphaned in
            // `elements` (they are not reached by the cascade, which only covers our own tables).
            $row = (new Query())->from(Table::TOPICS)->where(['id' => $this->id])->one();
            $this->_dying = $row === false || $row === null ? null : [
                'row' => $row,
                'postIds' => (new Query())->select('id')->from(Table::POSTS)->where(['topicId' => $this->id])->column(),
                'authors' => (new Query())
                    ->select(['authorId', 'n' => 'COUNT(*)'])
                    ->from(Table::POSTS)
                    ->where(['topicId' => $this->id, 'state' => Post::STATE_LIVE, 'isTrashed' => false])
                    ->andWhere(['not', ['authorId' => null]])
                    ->groupBy('authorId')
                    ->pairs(),
            ];
        }

        return true;
    }

    public function afterDelete(): void
    {
        $counters = Plugin::getInstance()->counters;

        if ($this->hardDelete) {
            if ($this->_dying !== null) {
                $counters->topicHardDeleted($this->_dying['row'], $this->_dying['authors']);

                foreach (array_chunk(array_map('intval', $this->_dying['postIds']), 500) as $chunk) {
                    Db::delete(\craft\db\Table::ELEMENTS, ['id' => $chunk]);
                    Db::delete(\craft\db\Table::SEARCHINDEX, ['elementId' => $chunk]);
                }
            }
        } else {
            $counters->topicTrashed($this);
        }

        parent::afterDelete();
    }

    public function afterRestore(): void
    {
        Plugin::getInstance()->counters->topicRestored($this);
        parent::afterRestore();
    }
}
