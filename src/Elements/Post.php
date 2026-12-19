<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Elements;

use CraftCms\Cms\Element\Actions\Delete;
use CraftCms\Cms\Element\Actions\Restore;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Shared\Enums\Color;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use CraftCms\RulesetValidation\Attributes\Ruleset;
use DateTime;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use JustinHoltWeb\Reunion\Elements\Actions\SetState;
use JustinHoltWeb\Reunion\Elements\Queries\PostQuery;
use JustinHoltWeb\Reunion\Elements\Validation\PostRules;
use JustinHoltWeb\Reunion\Reunion;
use JustinHoltWeb\Reunion\Services\Content;
use JustinHoltWeb\Reunion\Support\Db as ReunionDb;
use JustinHoltWeb\Reunion\Support\Table;
use Override;
use Stringable;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\t;

/**
 * One message in a topic — including the opening one, at position 1.
 *
 * Posts are elements for Craft search, the moderation index (with Craft's own status filter, bulk
 * actions and trash), and element queries. What keeps a forum with hundreds of thousands of them
 * cheap: no titles, no URIs, no drafts, no revisions, not localized (one `elements_sites` row),
 * and the search index is fed plain text from the sanitized body.
 *
 * **The body is hostile.** `source` is what the member typed and is only ever shown back to them
 * in a textarea; `bodyHtml` is Markdown → sanitizer output, re-rendered from `source` if the
 * sanitizer configuration has moved on since ({@see Content::VERSION}). {@see getBody()} is the
 * only thing a template should print raw.
 *
 * `position` is allocated inside the save transaction by incrementing the topic's
 * `lastPosition` — the row lock serialises posts to one topic and nothing else.
 */
#[Ruleset(PostRules::class)] // @phpstan-ignore argument.type
class Post extends Element
{
    public const string STATE_LIVE = 'live';

    public const string STATE_PENDING = 'pending';

    public const string STATE_SPAM = 'spam';

    public ?int $topicId = null;

    public ?int $authorId = null;

    public int $position = 0;

    public string $state = self::STATE_LIVE;

    public bool $isTrashed = false;

    public ?string $source = null;

    public ?string $bodyHtml = null;

    public int $purifierVersion = 0;

    public ?string $ipHash = null;

    public ?DateTimeInterface $postedAt = null;

    public ?DateTimeInterface $editedAt = null;

    public ?int $editorId = null;

    public int $editCount = 0;

    public int $reactionCount = 0;

    /** Set by the service when the edit should be logged, with an optional reason. */
    public ?string $editReason = null;

    public ?string $previousSource = null;

    private ?string $originalState = null;

    private ?Topic $topic = null;

    private ?User $author = null;

    private bool $authorLoaded = false;

    /** @var array<string, mixed>|null */
    private ?array $dying = null;

    /** @param array<string, mixed>|object $config */
    public function __construct($config = [])
    {
        parent::__construct($config);
        $this->originalState = $this->state;
        // Queue the search index update; see Topic::__construct().
        $this->updateSearchIndexImmediately ??= false;
    }

    #[Override]
    public static function displayName(): string
    {
        return t('Post', category: 'reunion');
    }

    #[Override]
    public static function lowerDisplayName(): string
    {
        return t('post', category: 'reunion');
    }

    #[Override]
    public static function pluralDisplayName(): string
    {
        return t('Posts', category: 'reunion');
    }

    #[Override]
    public static function pluralLowerDisplayName(): string
    {
        return t('posts', category: 'reunion');
    }

    #[Override]
    public static function refHandle(): ?string
    {
        return 'reunionPost';
    }

    #[Override]
    public static function hasTitles(): bool
    {
        return false;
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
        return Topic::statuses();
    }

    #[Override]
    public function getStatus(): ?string
    {
        return $this->state;
    }

    #[Override]
    public static function find(): PostQuery
    {
        return new PostQuery;
    }

    // Relations
    // -------------------------------------------------------------------------

    public function getTopic(): ?Topic
    {
        if ($this->topic === null && $this->topicId !== null) {
            $this->topic = Topic::find()->id($this->topicId)->status(null)->trashed(null)->one();
        }

        return $this->topic;
    }

    public function setTopic(?Topic $topic): void
    {
        $this->topic = $topic;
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

    public function getEditor(): ?User
    {
        return $this->editorId !== null ? Users::getUserById($this->editorId) : null;
    }

    public function getIsFirst(): bool
    {
        return $this->position === 1;
    }

    public function getIsLive(): bool
    {
        return $this->state === self::STATE_LIVE && ! $this->isTrashed && ! $this->trashed;
    }

    public function getIsAnswer(): bool
    {
        return $this->id !== null && $this->getTopic()?->acceptedPostId === $this->id;
    }

    public function getStateLabel(): string
    {
        return (string) (self::statuses()[$this->state]['label'] ?? $this->state);
    }

    // The body
    // -------------------------------------------------------------------------

    /**
     * The sanitized HTML, safe to print.
     *
     * Re-rendered from `source` when it was sanitized under an older configuration, so tightening
     * the allowlist in a release fixes content that is already stored.
     */
    public function getBody(): HtmlString
    {
        $content = Reunion::getInstance()->content;

        if ($this->purifierVersion !== $content->version() && $this->source !== null) {
            $this->bodyHtml = $content->render($this->source);
            $this->purifierVersion = $content->version();

            if ($this->id !== null) {
                DB::table(Table::POSTS)->where('id', $this->id)->update(['bodyHtml' => $this->bodyHtml, 'purifierVersion' => $this->purifierVersion]);
            }
        }

        return new HtmlString((string) $this->bodyHtml);
    }

    public function getPlainText(): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', (string) $this->bodyHtml)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    public function getExcerpt(int $length = 160): string
    {
        return Str::limit($this->getPlainText(), $length, '…', preserveWords: true);
    }

    /** `> quoted` Markdown of this post, for the reply box. */
    public function getQuoteSource(): string
    {
        $lines = preg_split('/\R/', trim((string) $this->source)) ?: [];

        return sprintf("> **@%s** wrote:\n", (string) ($this->getAuthor()->username ?? 'member'))
            .implode("\n", array_map(static fn ($l) => '> '.$l, $lines))."\n\n";
    }

    /** @return list<string> */
    #[Override]
    protected static function defineSearchableAttributes(): array
    {
        return ['plainText', 'authorName'];
    }

    #[Override]
    protected function searchKeywords(string $attribute): string
    {
        return match ($attribute) {
            'plainText' => $this->getPlainText(),
            'authorName' => (string) $this->getAuthor()?->username,
            default => parent::searchKeywords($attribute),
        };
    }

    #[Override]
    public function getUiLabel(): string
    {
        $excerpt = $this->getExcerpt(60);

        return $excerpt !== '' ? $excerpt : t('Post #{id}', ['id' => $this->id], category: 'reunion');
    }

    // URLs
    // -------------------------------------------------------------------------

    /** A permalink that survives the post moving pages: it resolves the page at request time. */
    #[Override]
    public function getUrl(): ?string
    {
        $base = Reunion::getInstance()->getSettings()->getForumPath();

        return $base === '' || $this->id === null ? null : Url::siteUrl(sprintf('%s/post/%d', $base, $this->id));
    }

    #[Override]
    protected function cpEditUrl(): ?string
    {
        return $this->topicId ? cp_url('reunion/topics/'.$this->topicId).'#post-'.$this->id : null;
    }

    // Authorization
    // -------------------------------------------------------------------------

    #[Override]
    public function canView(User $user): bool
    {
        return Reunion::getInstance()->access->canModerate($this->getTopic()?->getForum(), $user);
    }

    #[Override]
    public function canSave(User $user): bool
    {
        return Reunion::getInstance()->access->canModerate($this->getTopic()?->getForum(), $user);
    }

    #[Override]
    public function canDelete(User $user): bool
    {
        if ($this->position === 1) {
            return false;
        }

        return Reunion::getInstance()->access->canModerate($this->getTopic()?->getForum(), $user);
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
        return [
            ['key' => '*', 'label' => t('All posts', category: 'reunion'), 'criteria' => [], 'defaultSort' => ['postedAt', 'desc']],
            ['key' => 'held', 'label' => t('Awaiting review', category: 'reunion'), 'criteria' => ['status' => self::STATE_PENDING], 'defaultSort' => ['postedAt', 'asc']],
            ['key' => 'spam', 'label' => t('Spam', category: 'reunion'), 'criteria' => ['status' => self::STATE_SPAM], 'defaultSort' => ['postedAt', 'desc']],
        ];
    }

    /** @return list<mixed> */
    #[Override]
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

    /** @return array<int|string, mixed> */
    #[Override]
    protected static function defineSortOptions(): array
    {
        return [
            [
                'label' => t('Posted', category: 'reunion'),
                'orderBy' => 'reunion_posts.postedAt',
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
            'topic' => ['label' => t('Topic', category: 'reunion')],
            'author' => ['label' => t('Author', category: 'reunion')],
            'postedAt' => ['label' => t('Posted', category: 'reunion')],
            'position' => ['label' => t('#', category: 'reunion')],
        ];
    }

    /** @return list<string> */
    #[Override]
    protected static function defineDefaultTableAttributes(string $source): array
    {
        return ['topic', 'author', 'postedAt'];
    }

    #[Override]
    protected function attributeHtml(string $attribute): string|Stringable
    {
        return match ($attribute) {
            'topic' => e((string) $this->getTopic()?->title),
            'author' => e($this->getAuthorName()),
            'postedAt' => $this->postedAt ? I18N::getFormatter()->asDateTime($this->postedAt, 'short') : '',
            'position' => (string) $this->position,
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

        $content = Reunion::getInstance()->content;

        if ($this->source !== null) {
            $this->bodyHtml = $content->render($this->source);
            $this->purifierVersion = $content->version();
        }

        return parent::beforeSave($isNew);
    }

    #[Override]
    public function afterSave(bool $isNew): void
    {
        $counters = Reunion::getInstance()->counters;

        if ($isNew) {
            $this->position = $counters->allocatePosition((int) $this->topicId);

            DB::table(Table::POSTS)->insert([
                'id' => $this->id,
                'topicId' => $this->topicId,
                'authorId' => $this->authorId,
                'position' => $this->position,
                'state' => $this->state,
                'source' => $this->source,
                'bodyHtml' => $this->bodyHtml,
                'purifierVersion' => $this->purifierVersion,
                'ipHash' => $this->ipHash,
                'postedAt' => Query::prepareDateForDb($this->postedAt),
            ]);

            $counters->postInserted($this);
        } else {
            $previous = $this->previousSource;

            DB::table(Table::POSTS)->where('id', $this->id)->update([
                'source' => $this->source,
                'bodyHtml' => $this->bodyHtml,
                'purifierVersion' => $this->purifierVersion,
                'editedAt' => Query::prepareDateForDb($this->editedAt),
                'editorId' => $this->editorId,
                'editCount' => $this->editCount,
            ]);

            if ($previous !== null && $previous !== $this->source) {
                ReunionDb::insert(Table::POST_EDITS, [
                    'postId' => $this->id,
                    'editorId' => $this->editorId,
                    'source' => $previous,
                    'reason' => $this->editReason !== null ? mb_substr($this->editReason, 0, 255) : null,
                ]);
            }

            if ($this->originalState !== null && $this->state !== $this->originalState) {
                $counters->postStateChanged($this, $this->originalState, $this->state);
            }
        }

        $this->originalState = $this->state;
        $this->previousSource = null;
        $this->editReason = null;

        parent::afterSave($isNew);
    }

    #[Override]
    public function beforeDelete(): bool
    {
        if (! parent::beforeDelete()) {
            return false;
        }

        if ($this->hardDelete) {
            $row = DB::table(Table::POSTS)->where('id', $this->id)->first();
            $this->dying = $row === null ? null : (array) $row;
        }

        return true;
    }

    #[Override]
    public function afterDelete(): void
    {
        $counters = Reunion::getInstance()->counters;

        if ($this->hardDelete) {
            if ($this->dying !== null) {
                $counters->postHardDeleted($this->dying);
            }
        } else {
            $counters->postTrashed($this);
        }

        parent::afterDelete();
    }

    #[Override]
    public function afterRestore(): void
    {
        Reunion::getInstance()->counters->postRestored($this);
        parent::afterRestore();
    }
}
