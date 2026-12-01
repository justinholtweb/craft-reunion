<?php

declare(strict_types=1);

namespace justinholtweb\reunion\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\events\ConfigEvent;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use justinholtweb\reunion\models\Forum;
use justinholtweb\reunion\records\Table;
use RuntimeException;

/**
 * Forums: project config in, a mirrored table out.
 *
 * The project-config handler only writes the *configuration* columns. Counters and pointers are
 * content, owned by {@see Counters}, and nothing here ever writes them — a deploy that re-applies
 * a forum's config must not reset its topic count.
 */
class Forums extends Component
{
    public const CONFIG_KEY = 'reunion.forums';

    /** @var Forum[]|null in tree order */
    private ?array $_forums = null;

    /** @return Forum[] depth-first, siblings by sortOrder */
    public function getAllForums(): array
    {
        if ($this->_forums !== null) {
            return $this->_forums;
        }

        $rows = (new Query())->from(Table::FORUMS)->orderBy(['sortOrder' => SORT_ASC, 'id' => SORT_ASC])->all();
        $byParent = [];

        foreach ($rows as $row) {
            $byParent[(int)($row['parentId'] ?? 0)][] = new Forum($row);
        }

        $ordered = [];
        $walk = static function(int $parentId, array $seen) use (&$walk, &$ordered, $byParent): void {
            foreach ($byParent[$parentId] ?? [] as $forum) {
                if (isset($seen[$forum->id])) {
                    continue;
                }

                $ordered[] = $forum;
                $walk((int)$forum->id, $seen + [$forum->id => true]);
            }
        };
        $walk(0, []);

        // Anything whose parent vanished still has to be reachable.
        $placed = array_flip(array_map(static fn(Forum $f) => $f->id, $ordered));
        foreach ($rows as $row) {
            if (!isset($placed[(int)$row['id']])) {
                $ordered[] = new Forum($row);
            }
        }

        return $this->_forums = $ordered;
    }

    public function reset(): void
    {
        $this->_forums = null;
    }

    public function getForumById(?int $id): ?Forum
    {
        if ($id === null) {
            return null;
        }

        foreach ($this->getAllForums() as $forum) {
            if ($forum->id === $id) {
                return $forum;
            }
        }

        return null;
    }

    public function getForumByUid(string $uid): ?Forum
    {
        foreach ($this->getAllForums() as $forum) {
            if ($forum->uid === $uid) {
                return $forum;
            }
        }

        return null;
    }

    public function getForumByHandle(string $handle): ?Forum
    {
        foreach ($this->getAllForums() as $forum) {
            if ($forum->handle === $handle) {
                return $forum;
            }
        }

        return null;
    }

    public function getForumBySlug(string $slug): ?Forum
    {
        foreach ($this->getAllForums() as $forum) {
            if ($forum->slug === $slug) {
                return $forum;
            }
        }

        return null;
    }

    /** @return Forum[] */
    public function getChildren(?Forum $forum): array
    {
        $parentId = $forum?->id;

        return array_values(array_filter($this->getAllForums(), static fn(Forum $f) => $f->parentId === $parentId));
    }

    /** @return Forum[] */
    public function getRootForums(): array
    {
        return $this->getChildren(null);
    }

    /**
     * IDs of every forum above this one, nearest first. Guards against a cycle that a bad merge of
     * project config could produce, rather than looping forever.
     *
     * @return int[]
     */
    public function getAncestorIds(Forum $forum): array
    {
        $ids = [];
        $current = $forum;

        while ($current->parentId !== null && !in_array($current->parentId, $ids, true) && $current->parentId !== $forum->id) {
            $ids[] = $current->parentId;
            $current = $this->getForumById($current->parentId);

            if ($current === null) {
                break;
            }
        }

        return $ids;
    }

    /**
     * This forum and everything above it, sorted by ID — the order every counter update touches
     * forum rows in, so two transactions over overlapping chains cannot deadlock each other.
     *
     * @return int[]
     */
    public function getChainIds(int $forumId): array
    {
        $forum = $this->getForumById($forumId);

        if ($forum === null) {
            return [$forumId];
        }

        $ids = array_merge([$forumId], $this->getAncestorIds($forum));
        sort($ids);

        return array_values(array_unique($ids));
    }

    /** @return int[] this forum and every forum below it */
    public function getSubtreeIds(int $forumId): array
    {
        $ids = [$forumId];
        $queue = [$forumId];

        while ($queue !== []) {
            $parent = array_shift($queue);

            foreach ($this->getAllForums() as $forum) {
                if ($forum->parentId === $parent && !in_array($forum->id, $ids, true)) {
                    $ids[] = (int)$forum->id;
                    $queue[] = (int)$forum->id;
                }
            }
        }

        return $ids;
    }

    /** Forums that can hold topics, for "move to" selects. @return Forum[] */
    public function getTopicForums(): array
    {
        return array_values(array_filter($this->getAllForums(), static fn(Forum $f) => !$f->getIsCategory()));
    }

    // Saving
    // -------------------------------------------------------------------------

    public function saveForum(Forum $forum, bool $runValidation = true): bool
    {
        if ($forum->slug === '' && $forum->name !== '') {
            $forum->slug = StringHelper::toKebabCase(StringHelper::toAscii($forum->name));
            $forum->slug = trim((string)preg_replace('/[^a-z0-9\-]+/', '-', $forum->slug), '-');
        }

        if ($forum->handle === '' && $forum->name !== '') {
            $forum->handle = (string)preg_replace('/[^a-zA-Z0-9_]/', '', StringHelper::toCamelCase(StringHelper::toAscii($forum->name)));
        }

        if ($runValidation && !$forum->validate()) {
            return false;
        }

        $isNew = $forum->uid === null;

        if ($isNew) {
            $forum->uid = StringHelper::UUID();

            if ($forum->sortOrder === 0) {
                $forum->sortOrder = count($this->getChildren($forum->parentId !== null ? $this->getForumById($forum->parentId) : null)) + 1;
            }
        }

        Craft::$app->getProjectConfig()->set(
            self::CONFIG_KEY . '.' . $forum->uid,
            $forum->getConfig(),
            $isNew ? "Create forum “{$forum->handle}”" : "Update forum “{$forum->handle}”",
        );

        $forum->id = (int)Db::idByUid(Table::FORUMS, $forum->uid);
        $this->reset();

        return true;
    }

    public function handleChangedForum(ConfigEvent $event): void
    {
        $uid = (string)$event->tokenMatches[0];
        $data = $event->newValue;

        if (!is_array($data)) {
            return;
        }

        $parentId = null;
        $parentUid = $data['parent'] ?? null;

        if (is_string($parentUid) && $parentUid !== '') {
            Craft::$app->getProjectConfig()->processConfigChanges(self::CONFIG_KEY . '.' . $parentUid);
            $parentId = Db::idByUid(Table::FORUMS, $parentUid);
        }

        $columns = [
            'parentId' => $parentId,
            'name' => (string)($data['name'] ?? ''),
            'handle' => (string)($data['handle'] ?? ''),
            'slug' => (string)($data['slug'] ?? ''),
            'description' => $data['description'] ?? null,
            'type' => (string)($data['type'] ?? Forum::TYPE_FORUM),
            'readAccess' => (string)($data['readAccess'] ?? Forum::READ_PUBLIC),
            'postAccess' => (string)($data['postAccess'] ?? Forum::POST_MEMBERS),
            'isClosed' => (bool)($data['isClosed'] ?? false),
            'isQuestion' => (bool)($data['isQuestion'] ?? false),
            'enabled' => (bool)($data['enabled'] ?? true),
            'sortOrder' => (int)($data['sortOrder'] ?? 0),
        ];

        $id = Db::idByUid(Table::FORUMS, $uid);

        if ($id) {
            Db::update(Table::FORUMS, $columns, ['id' => $id]);
        } else {
            Db::insert(Table::FORUMS, $columns + ['uid' => $uid]);
        }

        $this->reset();
        \justinholtweb\reunion\Plugin::getInstance()?->access->reset();
    }

    /**
     * Delete a forum — refused while it holds topics or other forums.
     *
     * A forum's topics are content, and deleting a forum is a configuration change that will be
     * replayed on every environment by `project-config/apply`. Letting that cascade would mean a
     * deploy deleting production's conversations. Move or delete the topics first.
     */
    public function deleteForum(Forum $forum): bool
    {
        if ($this->getChildren($forum) !== []) {
            throw new RuntimeException(Craft::t('reunion', 'Move or delete the forums inside “{name}” first.', ['name' => $forum->name]));
        }

        if ($this->countTopics((int)$forum->id) > 0) {
            throw new RuntimeException(Craft::t('reunion', 'Move or delete the topics in “{name}” first.', ['name' => $forum->name]));
        }

        Craft::$app->getProjectConfig()->remove(self::CONFIG_KEY . '.' . $forum->uid, "Delete forum “{$forum->handle}”");

        // Directly as well: project config coalesces an add and a remove in one request into nothing.
        Db::delete(Table::FORUMS, ['uid' => $forum->uid]);
        $this->reset();

        return true;
    }

    public function handleDeletedForum(ConfigEvent $event): void
    {
        $uid = (string)$event->tokenMatches[0];
        $id = Db::idByUid(Table::FORUMS, $uid);

        // A forum another environment deleted while this one still has topics in it keeps its
        // row rather than cascading the topics away; it simply stops being configured.
        if ($id && $this->countTopics((int)$id) === 0) {
            Db::delete(Table::FORUMS, ['id' => $id]);
        } elseif ($id) {
            Db::update(Table::FORUMS, ['enabled' => false], ['id' => $id]);
        }

        $this->reset();
    }

    /** Topics in this forum including trashed ones. */
    public function countTopics(int $forumId): int
    {
        return (int)(new Query())->from(Table::TOPICS)->where(['forumId' => $forumId])->count();
    }

    /** @param string[] $uids in the new order, siblings only */
    public function reorder(array $uids): void
    {
        $projectConfig = Craft::$app->getProjectConfig();

        foreach (array_values($uids) as $i => $uid) {
            $forum = $this->getForumByUid((string)$uid);

            if ($forum !== null && $forum->sortOrder !== $i + 1) {
                $projectConfig->set(self::CONFIG_KEY . '.' . $uid . '.sortOrder', $i + 1, 'Reorder forums');
            }
        }

        $this->reset();
    }

    /** @return array<string, array<string, mixed>> */
    public function rebuildProjectConfig(): array
    {
        $config = [];

        foreach ($this->getAllForums() as $forum) {
            $config[(string)$forum->uid] = $forum->getConfig();
        }

        return $config;
    }
}
