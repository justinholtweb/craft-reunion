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
use craft\helpers\Html;
use craft\helpers\StringHelper;
use craft\helpers\Template;
use craft\helpers\UrlHelper;
use DateTime;
use justinholtweb\reunion\elements\actions\SetState;
use justinholtweb\reunion\elements\db\PostQuery;
use justinholtweb\reunion\Plugin;
use justinholtweb\reunion\records\Table;
use justinholtweb\reunion\services\Content;
use Twig\Markup;

/**
 * One message in a topic — including the opening one, at position 1.
 *
 * Posts are elements for Craft search, the moderation index (with Craft's own status filter, bulk
 * actions and trash), and element queries. What keeps a forum with hundreds of thousands of them
 * cheap: no titles, no URIs, no drafts, no revisions, not localized (one `elements_sites` row),
 * and the search index is fed plain text from the purified body.
 *
 * **The body is hostile.** `source` is what the member typed and is only ever shown back to them
 * in a textarea; `bodyHtml` is Markdown → HTMLPurifier output, re-rendered from `source` if the
 * purifier configuration has moved on since ({@see Content::VERSION}). {@see getBody()} is the only
 * thing a template should print raw.
 *
 * `position` is allocated inside the save transaction by incrementing the topic's
 * `lastPosition` — the row lock serialises posts to one topic and nothing else.
 */
class Post extends Element
{
    public const STATE_LIVE = 'live';
    public const STATE_PENDING = 'pending';
    public const STATE_SPAM = 'spam';

    public ?int $topicId = null;
    public ?int $authorId = null;
    public int $position = 0;
    public string $state = self::STATE_LIVE;
    public bool $isTrashed = false;
    public ?string $source = null;
    public ?string $bodyHtml = null;
    public int $purifierVersion = 0;
    public ?string $ipHash = null;
    public ?DateTime $postedAt = null;
    public ?DateTime $editedAt = null;
    public ?int $editorId = null;
    public int $editCount = 0;
    public int $reactionCount = 0;

    /** Set by the service when the edit should be logged, with an optional reason. */
    public ?string $editReason = null;
    public ?string $previousSource = null;

    private ?string $_originalState = null;
    private ?Topic $_topic = null;
    private ?User $_author = null;
    private bool $_authorLoaded = false;

    /** @var array<string, mixed>|null */
    private ?array $_dying = null;

    public function init(): void
    {
        parent::init();
        $this->_originalState = $this->state;
        // Always queue the search index update, never write it inside the save transaction.
        // Craft indexes inline on console requests, *after* afterSave() — i.e. after the topic
        // row lock — while a restore indexes inline *before* afterRestore(). Those two orders
        // deadlock against each other under concurrent posting; queueing removes one side.
        $this->updateSearchIndexImmediately ??= false;
    }

    public static function displayName(): string
    {
        return Craft::t('reunion', 'Post');
    }

    public static function lowerDisplayName(): string
    {
        return Craft::t('reunion', 'post');
    }

    public static function pluralDisplayName(): string
    {
        return Craft::t('reunion', 'Posts');
    }

    public static function pluralLowerDisplayName(): string
    {
        return Craft::t('reunion', 'posts');
    }

    public static function refHandle(): ?string
    {
        return 'reunionPost';
    }

    public static function hasTitles(): bool
    {
        return false;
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
        return Topic::statuses();
    }

    public function getStatus(): ?string
    {
        return $this->state;
    }

    /** @return PostQuery */
    public static function find(): ElementQueryInterface
    {
        return new PostQuery(static::class);
    }

    public function datetimeAttributes(): array
    {
        return array_merge(parent::datetimeAttributes(), ['postedAt', 'editedAt']);
    }

    protected function defineRules(): array
    {
        $rules = parent::defineRules();
        $rules[] = [['topicId'], 'required'];
        $rules[] = [['state'], 'in', 'range' => array_keys(self::statuses())];

        return $rules;
    }

    // Relations
    // -------------------------------------------------------------------------

    public function getTopic(): ?Topic
    {
        if ($this->_topic === null && $this->topicId !== null) {
            $this->_topic = Topic::find()->id($this->topicId)->status(null)->trashed(null)->one();
        }

        return $this->_topic;
    }

    public function setTopic(?Topic $topic): void
    {
        $this->_topic = $topic;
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

    public function getEditor(): ?User
    {
        return $this->editorId !== null ? Craft::$app->getUsers()->getUserById($this->editorId) : null;
    }

    public function getIsFirst(): bool
    {
        return $this->position === 1;
    }

    public function getIsLive(): bool
    {
        return $this->state === self::STATE_LIVE && !$this->isTrashed && !$this->trashed;
    }

    public function getIsAnswer(): bool
    {
        return $this->id !== null && $this->getTopic()?->acceptedPostId === $this->id;
    }

    public function getStateLabel(): string
    {
        return (string)(self::statuses()[$this->state]['label'] ?? $this->state);
    }

    // The body
    // -------------------------------------------------------------------------

    /**
     * The purified HTML, safe to print.
     *
     * Re-rendered from `source` when it was purified under an older configuration, so tightening
     * the allowlist in a release fixes content that is already stored.
     */
    public function getBody(): Markup
    {
        $content = Plugin::getInstance()->content;

        if ($this->purifierVersion !== $content->version() && $this->source !== null) {
            $this->bodyHtml = $content->render($this->source);
            $this->purifierVersion = $content->version();

            if ($this->id !== null) {
                Db::update(Table::POSTS, ['bodyHtml' => $this->bodyHtml, 'purifierVersion' => $this->purifierVersion], ['id' => $this->id], [], false);
            }
        }

        return Template::raw((string)$this->bodyHtml);
    }

    public function getPlainText(): string
    {
        return trim((string)preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', (string)$this->bodyHtml)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    public function getExcerpt(int $length = 160): string
    {
        return StringHelper::safeTruncate($this->getPlainText(), $length, '…');
    }

    /** `> quoted` Markdown of this post, for the reply box. */
    public function getQuoteSource(): string
    {
        $lines = preg_split('/\R/', trim((string)$this->source)) ?: [];

        return sprintf("> **@%s** wrote:\n", (string)($this->getAuthor()?->username ?? 'member'))
            . implode("\n", array_map(static fn($l) => '> ' . $l, $lines)) . "\n\n";
    }

    protected static function defineSearchableAttributes(): array
    {
        return ['plainText', 'authorName'];
    }

    protected function searchKeywords(string $attribute): string
    {
        return match ($attribute) {
            'plainText' => $this->getPlainText(),
            'authorName' => (string)$this->getAuthor()?->username,
            default => parent::searchKeywords($attribute),
        };
    }

    public function getUiLabel(): string
    {
        $excerpt = $this->getExcerpt(60);

        return $excerpt !== '' ? $excerpt : Craft::t('reunion', 'Post #{id}', ['id' => $this->id]);
    }

    // URLs
    // -------------------------------------------------------------------------

    /** A permalink that survives the post moving pages: it resolves the page at request time. */
    public function getUrl(): ?string
    {
        $base = Plugin::getInstance()->getSettings()->getForumPath();

        return $base === '' || $this->id === null ? null : UrlHelper::siteUrl(sprintf('%s/post/%d', $base, $this->id));
    }

    protected function cpEditUrl(): ?string
    {
        return $this->topicId ? UrlHelper::cpUrl('reunion/topics/' . $this->topicId) . '#post-' . $this->id : null;
    }

    // Authorization
    // -------------------------------------------------------------------------

    public function canView(User $user): bool
    {
        return parent::canView($user) || Plugin::getInstance()->access->canModerate($this->getTopic()?->getForum(), $user);
    }

    public function canSave(User $user): bool
    {
        return parent::canSave($user) || Plugin::getInstance()->access->canModerate($this->getTopic()?->getForum(), $user);
    }

    public function canDelete(User $user): bool
    {
        if ($this->position === 1) {
            return false;
        }

        return parent::canDelete($user) || Plugin::getInstance()->access->canModerate($this->getTopic()?->getForum(), $user);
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
        return [
            ['key' => '*', 'label' => Craft::t('reunion', 'All posts'), 'criteria' => [], 'defaultSort' => ['postedAt', 'desc']],
            ['key' => 'held', 'label' => Craft::t('reunion', 'Awaiting review'), 'criteria' => ['status' => self::STATE_PENDING], 'defaultSort' => ['postedAt', 'asc']],
            ['key' => 'spam', 'label' => Craft::t('reunion', 'Spam'), 'criteria' => ['status' => self::STATE_SPAM], 'defaultSort' => ['postedAt', 'desc']],
        ];
    }

    protected static function defineActions(string $source): array
    {
        return [
            ['type' => SetState::class, 'state' => self::STATE_LIVE],
            ['type' => SetState::class, 'state' => self::STATE_PENDING],
            ['type' => SetState::class, 'state' => self::STATE_SPAM],
            Delete::class,
            Restore::class,
        ];
    }

    protected static function defineSortOptions(): array
    {
        return [
            [
                'label' => Craft::t('reunion', 'Posted'),
                'orderBy' => 'reunion_posts.postedAt',
                'attribute' => 'postedAt',
                'defaultDir' => 'desc',
            ],
        ];
    }

    protected static function defineTableAttributes(): array
    {
        return [
            'topic' => ['label' => Craft::t('reunion', 'Topic')],
            'author' => ['label' => Craft::t('reunion', 'Author')],
            'postedAt' => ['label' => Craft::t('reunion', 'Posted')],
            'position' => ['label' => Craft::t('reunion', '#')],
        ];
    }

    protected static function defineDefaultTableAttributes(string $source): array
    {
        return ['topic', 'author', 'postedAt'];
    }

    protected function attributeHtml(string $attribute): string
    {
        return match ($attribute) {
            'topic' => Html::encode((string)$this->getTopic()?->title),
            'author' => Html::encode($this->getAuthorName()),
            'postedAt' => $this->postedAt ? Craft::$app->getFormatter()->asDatetime($this->postedAt, 'short') : '',
            'position' => (string)$this->position,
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

        $content = Plugin::getInstance()->content;

        if ($this->source !== null) {
            $this->bodyHtml = $content->render($this->source);
            $this->purifierVersion = $content->version();
        }

        return parent::beforeSave($isNew);
    }

    public function afterSave(bool $isNew): void
    {
        $counters = Plugin::getInstance()->counters;

        if ($isNew) {
            $this->position = $counters->allocatePosition((int)$this->topicId);

            Db::insert(Table::POSTS, [
                'id' => $this->id,
                'topicId' => $this->topicId,
                'authorId' => $this->authorId,
                'position' => $this->position,
                'state' => $this->state,
                'source' => $this->source,
                'bodyHtml' => $this->bodyHtml,
                'purifierVersion' => $this->purifierVersion,
                'ipHash' => $this->ipHash,
                'postedAt' => Db::prepareDateForDb($this->postedAt),
            ]);

            $counters->postInserted($this);
        } else {
            $previous = $this->previousSource;

            Db::update(Table::POSTS, [
                'source' => $this->source,
                'bodyHtml' => $this->bodyHtml,
                'purifierVersion' => $this->purifierVersion,
                'editedAt' => Db::prepareDateForDb($this->editedAt),
                'editorId' => $this->editorId,
                'editCount' => $this->editCount,
            ], ['id' => $this->id]);

            if ($previous !== null && $previous !== $this->source) {
                Db::insert(Table::POST_EDITS, [
                    'postId' => $this->id,
                    'editorId' => $this->editorId,
                    'source' => $previous,
                    'reason' => $this->editReason !== null ? mb_substr($this->editReason, 0, 255) : null,
                ]);
            }

            if ($this->_originalState !== null && $this->state !== $this->_originalState) {
                $counters->postStateChanged($this, $this->_originalState, $this->state);
            }
        }

        $this->_originalState = $this->state;
        $this->previousSource = null;
        $this->editReason = null;

        parent::afterSave($isNew);
    }

    public function beforeDelete(): bool
    {
        if (!parent::beforeDelete()) {
            return false;
        }

        if ($this->hardDelete) {
            $row = (new Query())->from(Table::POSTS)->where(['id' => $this->id])->one();
            $this->_dying = is_array($row) ? $row : null;
        }

        return true;
    }

    public function afterDelete(): void
    {
        $counters = Plugin::getInstance()->counters;

        if ($this->hardDelete) {
            if ($this->_dying !== null) {
                $counters->postHardDeleted($this->_dying);
            }
        } else {
            $counters->postTrashed($this);
        }

        parent::afterDelete();
    }

    public function afterRestore(): void
    {
        Plugin::getInstance()->counters->postRestored($this);
        parent::afterRestore();
    }
}
