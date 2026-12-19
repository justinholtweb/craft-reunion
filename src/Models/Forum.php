<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Models;

use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Url;
use DateTimeInterface;
use JustinHoltWeb\Reunion\Elements\Post;
use JustinHoltWeb\Reunion\Elements\Topic;
use JustinHoltWeb\Reunion\Reunion;
use Override;
use Stringable;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\currentUserElement;
use function CraftCms\Cms\t;

/**
 * A place topics live.
 *
 * Configuration (everything but the counters) is project config; the counters and pointers are
 * content and live only in `reunion_forums`. They include every forum below this one, which is
 * what a forum index shows.
 */
class Forum extends Model implements Stringable
{
    public const string TYPE_CATEGORY = 'category';

    public const string TYPE_FORUM = 'forum';

    public const string READ_PUBLIC = 'public';

    public const string READ_MEMBERS = 'members';

    public const string READ_RESTRICTED = 'restricted';

    public const string POST_MEMBERS = 'members';

    public const string POST_MODERATORS = 'moderators';

    public const string POST_RESTRICTED = 'restricted';

    public ?int $id = null;

    public ?string $uid = null;

    public ?int $parentId = null;

    public ?string $name = '';

    public ?string $handle = '';

    public ?string $slug = '';

    public ?string $description = null;

    public ?string $type = self::TYPE_FORUM;

    public ?string $readAccess = self::READ_PUBLIC;

    public ?string $postAccess = self::POST_MEMBERS;

    public bool $isClosed = false;

    public bool $isQuestion = false;

    public bool $enabled = true;

    public int $sortOrder = 0;

    public int $topicCount = 0;

    public int $postCount = 0;

    public ?int $lastPostId = null;

    public ?int $lastTopicId = null;

    public ?DateTimeInterface $lastPostAt = null;

    public ?DateTimeInterface $dateCreated = null;

    public ?DateTimeInterface $dateUpdated = null;

    /** Set while editing, before the parent has an ID in this environment. */
    public ?string $parentUid = null;

    /**
     * A forum from its `reunion_forums` row. Columns are cast here rather than trusted: drivers
     * disagree on whether integers and booleans come back as strings.
     */
    public static function fromRow(object|array $row): self
    {
        $row = (array) $row;
        $int = static fn (string $k): ?int => isset($row[$k]) && $row[$k] !== '' ? (int) $row[$k] : null;
        $date = static fn (string $k): ?DateTimeInterface => isset($row[$k]) && $row[$k] !== '' ? (DateTimeHelper::toDateTime($row[$k]) ?: null) : null;

        $forum = new self;
        $forum->id = $int('id');
        $forum->uid = isset($row['uid']) ? (string) $row['uid'] : null;
        $forum->parentId = $int('parentId');
        $forum->name = (string) ($row['name'] ?? '');
        $forum->handle = (string) ($row['handle'] ?? '');
        $forum->slug = (string) ($row['slug'] ?? '');
        $forum->description = isset($row['description']) ? (string) $row['description'] : null;
        $forum->type = (string) ($row['type'] ?? self::TYPE_FORUM);
        $forum->readAccess = (string) ($row['readAccess'] ?? self::READ_PUBLIC);
        $forum->postAccess = (string) ($row['postAccess'] ?? self::POST_MEMBERS);
        $forum->isClosed = (bool) ($row['isClosed'] ?? false);
        $forum->isQuestion = (bool) ($row['isQuestion'] ?? false);
        $forum->enabled = (bool) ($row['enabled'] ?? true);
        $forum->sortOrder = (int) ($row['sortOrder'] ?? 0);
        $forum->topicCount = (int) ($row['topicCount'] ?? 0);
        $forum->postCount = (int) ($row['postCount'] ?? 0);
        $forum->lastPostId = $int('lastPostId');
        $forum->lastTopicId = $int('lastTopicId');
        $forum->lastPostAt = $date('lastPostAt');
        $forum->dateCreated = $date('dateCreated');
        $forum->dateUpdated = $date('dateUpdated');

        return $forum;
    }

    /** @return array<string, mixed> */
    #[Override]
    public function getRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'handle' => ['required', 'string', 'max:64', 'regex:/^[a-zA-Z][a-zA-Z0-9_]*$/'],
            'slug' => ['required', 'string', 'max:128', 'regex:/^[a-z0-9][a-z0-9\-]*$/'],
            'description' => ['nullable', 'string'],
            'type' => ['in:'.self::TYPE_CATEGORY.','.self::TYPE_FORUM],
            'readAccess' => ['in:'.implode(',', [self::READ_PUBLIC, self::READ_MEMBERS, self::READ_RESTRICTED])],
            'postAccess' => ['in:'.implode(',', [self::POST_MEMBERS, self::POST_MODERATORS, self::POST_RESTRICTED])],
            'parentId' => ['nullable', 'integer'],
        ];
    }

    #[Override]
    protected function checks(): void
    {
        $this->checkUnique('handle');
        $this->checkUnique('slug');
        $this->checkParent();
    }

    private function checkUnique(string $attribute): void
    {
        if ($this->hasErrors($attribute)) {
            return;
        }

        foreach (Reunion::getInstance()->forums->getAllForums() as $other) {
            if ($other->uid !== $this->uid && strcasecmp((string) $other->$attribute, (string) $this->$attribute) === 0) {
                $this->addError($attribute, t('That {attribute} is already taken.', ['attribute' => $attribute], category: 'reunion'));

                return;
            }
        }
    }

    private function checkParent(): void
    {
        if ($this->parentId === null) {
            return;
        }

        if ($this->id !== null && $this->parentId === $this->id) {
            $this->addError('parentId', t('A forum cannot be its own parent.', category: 'reunion'));

            return;
        }

        $forums = Reunion::getInstance()->forums;
        $parent = $forums->getForumById($this->parentId);

        if ($parent === null) {
            $this->addError('parentId', t('That parent forum does not exist.', category: 'reunion'));

            return;
        }

        if ($this->id !== null && in_array($this->id, $forums->getAncestorIds($parent), true)) {
            $this->addError('parentId', t('A forum cannot be moved inside itself.', category: 'reunion'));
        }
    }

    #[Override]
    public function __toString(): string
    {
        return (string) $this->name;
    }

    public function getIsCategory(): bool
    {
        return $this->type === self::TYPE_CATEGORY;
    }

    public function getParent(): ?Forum
    {
        return $this->parentId !== null ? Reunion::getInstance()->forums->getForumById($this->parentId) : null;
    }

    /** @return list<Forum> */
    public function getChildren(): array
    {
        return Reunion::getInstance()->forums->getChildren($this);
    }

    /**
     * Children the current user may see.
     *
     * @return list<Forum>
     */
    public function getVisibleChildren(): array
    {
        $access = Reunion::getInstance()->access;
        $user = currentUserElement();

        return array_values(array_filter($this->getChildren(), static fn (Forum $f) => $access->canView($f, $user)));
    }

    /** @return list<Forum> root first */
    public function getAncestors(): array
    {
        $forums = Reunion::getInstance()->forums;

        return array_values(array_filter(array_map(
            static fn (int $id) => $forums->getForumById($id),
            array_reverse($forums->getAncestorIds($this)),
        )));
    }

    public function getDepth(): int
    {
        return count(Reunion::getInstance()->forums->getAncestorIds($this));
    }

    public function getUrl(): ?string
    {
        $base = Reunion::getInstance()->getSettings()->getForumPath();

        return $base === '' ? null : Url::siteUrl($base.'/f/'.$this->slug);
    }

    public function getCpEditUrl(): string
    {
        return cp_url('reunion/forums/'.$this->id);
    }

    public function getLastPost(): ?Post
    {
        return $this->lastPostId !== null ? Post::find()->id($this->lastPostId)->status(null)->one() : null;
    }

    public function getLastTopic(): ?Topic
    {
        return $this->lastTopicId !== null ? Topic::find()->id($this->lastTopicId)->status(null)->one() : null;
    }

    public function getReadAccessLabel(): string
    {
        return match ($this->readAccess) {
            self::READ_MEMBERS => t('Signed-in members', category: 'reunion'),
            self::READ_RESTRICTED => t('Restricted to permitted groups', category: 'reunion'),
            default => t('Everyone', category: 'reunion'),
        };
    }

    public function getPostAccessLabel(): string
    {
        return match ($this->postAccess) {
            self::POST_MODERATORS => t('Moderators start topics', category: 'reunion'),
            self::POST_RESTRICTED => t('Permitted groups only', category: 'reunion'),
            default => t('Any member who can read it', category: 'reunion'),
        };
    }

    /** @return array<string, mixed> */
    public function getConfig(): array
    {
        $parent = $this->parentUid;

        if ($parent === null && $this->parentId !== null) {
            $parent = Reunion::getInstance()->forums->getForumById($this->parentId)?->uid;
        }

        return [
            'name' => (string) $this->name,
            'handle' => (string) $this->handle,
            'slug' => (string) $this->slug,
            'description' => $this->description,
            'parent' => $parent,
            'type' => (string) $this->type,
            'readAccess' => (string) $this->readAccess,
            'postAccess' => (string) $this->postAccess,
            'isClosed' => $this->isClosed,
            'isQuestion' => $this->isQuestion,
            'enabled' => $this->enabled,
            'sortOrder' => $this->sortOrder,
        ];
    }
}
