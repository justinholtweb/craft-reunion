<?php

declare(strict_types=1);

namespace justinholtweb\reunion\models;

use Craft;
use craft\base\Model;
use craft\helpers\UrlHelper;
use DateTime;
use justinholtweb\reunion\elements\Post;
use justinholtweb\reunion\elements\Topic;
use justinholtweb\reunion\Plugin;

/**
 * A place topics live.
 *
 * Configuration (everything but the counters) is project config; the counters and pointers are
 * content and live only in `reunion_forums`. They include every forum below this one, which is
 * what a forum index shows.
 */
class Forum extends Model
{
    public const TYPE_CATEGORY = 'category';
    public const TYPE_FORUM = 'forum';

    public const READ_PUBLIC = 'public';
    public const READ_MEMBERS = 'members';
    public const READ_RESTRICTED = 'restricted';

    public const POST_MEMBERS = 'members';
    public const POST_MODERATORS = 'moderators';
    public const POST_RESTRICTED = 'restricted';

    public ?int $id = null;
    public ?string $uid = null;
    public ?int $parentId = null;
    public string $name = '';
    public string $handle = '';
    public string $slug = '';
    public ?string $description = null;
    public string $type = self::TYPE_FORUM;
    public string $readAccess = self::READ_PUBLIC;
    public string $postAccess = self::POST_MEMBERS;
    public bool $isClosed = false;
    public bool $isQuestion = false;
    public bool $enabled = true;
    public int $sortOrder = 0;

    public int $topicCount = 0;
    public int $postCount = 0;
    public ?int $lastPostId = null;
    public ?int $lastTopicId = null;
    public ?DateTime $lastPostAt = null;
    public ?DateTime $dateCreated = null;
    public ?DateTime $dateUpdated = null;

    /** Set while editing, before the parent has an ID in this environment. */
    public ?string $parentUid = null;

    public function datetimeAttributes(): array
    {
        return ['lastPostAt', 'dateCreated', 'dateUpdated'];
    }

    protected function defineRules(): array
    {
        return [
            [['name', 'handle', 'slug'], 'required'],
            [['name'], 'string', 'max' => 255],
            [['handle'], 'match', 'pattern' => '/^[a-zA-Z][a-zA-Z0-9_]*$/'],
            [['handle'], 'string', 'max' => 64],
            [['slug'], 'match', 'pattern' => '/^[a-z0-9][a-z0-9\-]*$/'],
            [['slug'], 'string', 'max' => 128],
            [['type'], 'in', 'range' => [self::TYPE_CATEGORY, self::TYPE_FORUM]],
            [['readAccess'], 'in', 'range' => [self::READ_PUBLIC, self::READ_MEMBERS, self::READ_RESTRICTED]],
            [['postAccess'], 'in', 'range' => [self::POST_MEMBERS, self::POST_MODERATORS, self::POST_RESTRICTED]],
            [['handle'], 'validateUnique', 'skipOnEmpty' => false],
            [['slug'], 'validateUnique', 'skipOnEmpty' => false],
            [['parentId'], 'validateParent', 'skipOnEmpty' => false],
        ];
    }

    public function validateUnique(string $attribute): void
    {
        foreach (Plugin::getInstance()->forums->getAllForums() as $other) {
            if ($other->uid !== $this->uid && strcasecmp((string)$other->$attribute, (string)$this->$attribute) === 0) {
                $this->addError($attribute, Craft::t('reunion', 'That {attribute} is already taken.', ['attribute' => $attribute]));

                return;
            }
        }
    }

    public function validateParent(): void
    {
        if ($this->parentId === null) {
            return;
        }

        if ($this->id !== null && $this->parentId === $this->id) {
            $this->addError('parentId', Craft::t('reunion', 'A forum cannot be its own parent.'));

            return;
        }

        $forums = Plugin::getInstance()->forums;
        $parent = $forums->getForumById($this->parentId);

        if ($parent === null) {
            $this->addError('parentId', Craft::t('reunion', 'That parent forum does not exist.'));

            return;
        }

        if ($this->id !== null && in_array($this->id, $forums->getAncestorIds($parent), true)) {
            $this->addError('parentId', Craft::t('reunion', 'A forum cannot be moved inside itself.'));
        }
    }

    public function __toString(): string
    {
        return $this->name;
    }

    public function getIsCategory(): bool
    {
        return $this->type === self::TYPE_CATEGORY;
    }

    public function getParent(): ?Forum
    {
        return $this->parentId !== null ? Plugin::getInstance()->forums->getForumById($this->parentId) : null;
    }

    /** @return Forum[] */
    public function getChildren(): array
    {
        return Plugin::getInstance()->forums->getChildren($this);
    }

    /** Children the current user may see. */
    public function getVisibleChildren(): array
    {
        $access = Plugin::getInstance()->access;
        $user = Craft::$app->getUser()->getIdentity();

        return array_values(array_filter($this->getChildren(), static fn(Forum $f) => $access->canView($f, $user)));
    }

    /** @return Forum[] root first */
    public function getAncestors(): array
    {
        $forums = Plugin::getInstance()->forums;

        return array_values(array_filter(array_map(
            static fn(int $id) => $forums->getForumById($id),
            array_reverse($forums->getAncestorIds($this)),
        )));
    }

    public function getDepth(): int
    {
        return count(Plugin::getInstance()->forums->getAncestorIds($this));
    }

    public function getUrl(): ?string
    {
        $base = Plugin::getInstance()->getSettings()->getForumPath();

        return $base === '' ? null : UrlHelper::siteUrl($base . '/f/' . $this->slug);
    }

    public function getCpEditUrl(): string
    {
        return UrlHelper::cpUrl('reunion/forums/' . $this->id);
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
            self::READ_MEMBERS => Craft::t('reunion', 'Signed-in members'),
            self::READ_RESTRICTED => Craft::t('reunion', 'Restricted to permitted groups'),
            default => Craft::t('reunion', 'Everyone'),
        };
    }

    public function getPostAccessLabel(): string
    {
        return match ($this->postAccess) {
            self::POST_MODERATORS => Craft::t('reunion', 'Moderators start topics'),
            self::POST_RESTRICTED => Craft::t('reunion', 'Permitted groups only'),
            default => Craft::t('reunion', 'Any member who can read it'),
        };
    }

    /** @return array<string, mixed> */
    public function getConfig(): array
    {
        $parent = $this->parentUid;

        if ($parent === null && $this->parentId !== null) {
            $parent = Plugin::getInstance()->forums->getForumById($this->parentId)?->uid;
        }

        return [
            'name' => $this->name,
            'handle' => $this->handle,
            'slug' => $this->slug,
            'description' => $this->description,
            'parent' => $parent,
            'type' => $this->type,
            'readAccess' => $this->readAccess,
            'postAccess' => $this->postAccess,
            'isClosed' => $this->isClosed,
            'isQuestion' => $this->isQuestion,
            'enabled' => $this->enabled,
            'sortOrder' => $this->sortOrder,
        ];
    }
}
