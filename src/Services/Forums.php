<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Services;

use CraftCms\Cms\ProjectConfig\Events\ConfigEvent;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Str;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\Reunion\Models\Forum;
use JustinHoltWeb\Reunion\Support\Table;
use RuntimeException;

use function CraftCms\Cms\t;

/**
 * Forums: project config in, a mirrored table out.
 *
 * The project-config handler only writes the *configuration* columns. Counters and pointers are
 * content, owned by {@see Counters}, and nothing here ever writes them — a deploy that re-applies
 * a forum's config must not reset its topic count.
 */
class Forums
{
    public const string CONFIG_KEY = 'reunion.forums';

    /** @var list<Forum>|null in tree order */
    private ?array $forums = null;

    /** @return list<Forum> depth-first, siblings by sortOrder */
    public function getAllForums(): array
    {
        if ($this->forums !== null) {
            return $this->forums;
        }

        $all = DB::table(Table::FORUMS)->orderBy('sortOrder')->orderBy('id')->get()
            ->map(static fn (object $row) => Forum::fromRow($row))
            ->all();
        $byParent = [];

        foreach ($all as $forum) {
            $byParent[$forum->parentId ?? 0][] = $forum;
        }

        $ordered = [];
        $walk = static function (int $parentId, array $seen) use (&$walk, &$ordered, $byParent): void {
            foreach ($byParent[$parentId] ?? [] as $forum) {
                if (isset($seen[$forum->id])) {
                    continue;
                }

                $ordered[] = $forum;
                $walk((int) $forum->id, $seen + [$forum->id => true]);
            }
        };
        $walk(0, []);

        // Anything whose parent vanished still has to be reachable.
        $placed = array_flip(array_map(static fn (Forum $f) => $f->id, $ordered));

        foreach ($all as $forum) {
            if (! isset($placed[$forum->id])) {
                $ordered[] = $forum;
            }
        }

        return $this->forums = $ordered;
    }

    public function reset(): void
    {
        $this->forums = null;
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

    /** @return list<Forum> */
    public function getChildren(?Forum $forum): array
    {
        $parentId = $forum?->id;

        return array_values(array_filter($this->getAllForums(), static fn (Forum $f) => $f->parentId === $parentId));
    }

    /** @return list<Forum> */
    public function getRootForums(): array
    {
        return $this->getChildren(null);
    }

    /**
     * IDs of every forum above this one, nearest first. Guards against a cycle that a bad merge of
     * project config could produce, rather than looping forever.
     *
     * @return list<int>
     */
    public function getAncestorIds(Forum $forum): array
    {
        $ids = [];
        $current = $forum;

        while ($current->parentId !== null && ! in_array($current->parentId, $ids, true) && $current->parentId !== $forum->id) {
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
     * forum rows in, so two transactions over overlapping chains can't deadlock each other.
     *
     * @return list<int>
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

    /** @return list<int> this forum and every forum below it */
    public function getSubtreeIds(int $forumId): array
    {
        $ids = [$forumId];
        $queue = [$forumId];

        while ($queue !== []) {
            $parent = array_shift($queue);

            foreach ($this->getAllForums() as $forum) {
                if ($forum->parentId === $parent && ! in_array($forum->id, $ids, true)) {
                    $ids[] = (int) $forum->id;
                    $queue[] = (int) $forum->id;
                }
            }
        }

        return $ids;
    }

    /**
     * Forums that can hold topics, for "move to" selects.
     *
     * @return list<Forum>
     */
    public function getTopicForums(): array
    {
        return array_values(array_filter($this->getAllForums(), static fn (Forum $f) => ! $f->getIsCategory()));
    }

    // Saving
    // -------------------------------------------------------------------------

    public function saveForum(Forum $forum, bool $runValidation = true): bool
    {
        if ((string) $forum->slug === '' && (string) $forum->name !== '') {
            $forum->slug = trim((string) preg_replace('/[^a-z0-9\-]+/', '-', Str::slug(Str::ascii((string) $forum->name))), '-');
        }

        if ((string) $forum->handle === '' && (string) $forum->name !== '') {
            $forum->handle = (string) preg_replace('/[^a-zA-Z0-9_]/', '', Str::camel(Str::ascii((string) $forum->name)));
        }

        if ($runValidation && ! $forum->validate()) {
            return false;
        }

        $isNew = $forum->uid === null;

        if ($isNew) {
            $forum->uid = (string) Str::uuid();

            if ($forum->sortOrder === 0) {
                $forum->sortOrder = count($this->getChildren($forum->parentId !== null ? $this->getForumById($forum->parentId) : null)) + 1;
            }
        }

        ProjectConfig::set(
            self::CONFIG_KEY.'.'.$forum->uid,
            $forum->getConfig(),
            $isNew ? "Create forum “{$forum->handle}”" : "Update forum “{$forum->handle}”",
        );

        $forum->id = $this->idByUid($forum->uid);
        $this->reset();

        return true;
    }

    public function handleChangedForum(ConfigEvent $event): void
    {
        $uid = (string) $event->tokenMatches[0];
        $data = $event->newValue;

        if (! is_array($data)) {
            return;
        }

        $parentId = null;
        $parentUid = $data['parent'] ?? null;

        if (is_string($parentUid) && $parentUid !== '') {
            ProjectConfig::processConfigChanges(self::CONFIG_KEY.'.'.$parentUid);
            $parentId = $this->idByUid($parentUid);
        }

        $columns = [
            'parentId' => $parentId,
            'name' => (string) ($data['name'] ?? ''),
            'handle' => (string) ($data['handle'] ?? ''),
            'slug' => (string) ($data['slug'] ?? ''),
            'description' => $data['description'] ?? null,
            'type' => (string) ($data['type'] ?? Forum::TYPE_FORUM),
            'readAccess' => (string) ($data['readAccess'] ?? Forum::READ_PUBLIC),
            'postAccess' => (string) ($data['postAccess'] ?? Forum::POST_MEMBERS),
            'isClosed' => (bool) ($data['isClosed'] ?? false),
            'isQuestion' => (bool) ($data['isQuestion'] ?? false),
            'enabled' => (bool) ($data['enabled'] ?? true),
            'sortOrder' => (int) ($data['sortOrder'] ?? 0),
            'dateUpdated' => Query::prepareDateForDb(now()),
        ];

        $id = $this->idByUid($uid);

        if ($id) {
            DB::table(Table::FORUMS)->where('id', $id)->update($columns);
        } else {
            DB::table(Table::FORUMS)->insert($columns + ['uid' => $uid, 'dateCreated' => $columns['dateUpdated']]);
        }

        $this->reset();
        app(Access::class)->reset();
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
            throw new RuntimeException(t('Move or delete the forums inside “{name}” first.', ['name' => $forum->name], category: 'reunion'));
        }

        if ($this->countTopics((int) $forum->id) > 0) {
            throw new RuntimeException(t('Move or delete the topics in “{name}” first.', ['name' => $forum->name], category: 'reunion'));
        }

        ProjectConfig::remove(self::CONFIG_KEY.'.'.$forum->uid, "Delete forum “{$forum->handle}”");

        // Directly as well: project config coalesces an add and a remove in one request into nothing.
        DB::table(Table::FORUMS)->where('uid', $forum->uid)->delete();
        $this->reset();
        app(Access::class)->reset();

        return true;
    }

    public function handleDeletedForum(ConfigEvent $event): void
    {
        $uid = (string) $event->tokenMatches[0];
        $id = $this->idByUid($uid);

        // A forum another environment deleted while this one still has topics in it keeps its
        // row rather than cascading the topics away; it simply stops being configured.
        if ($id && $this->countTopics($id) === 0) {
            DB::table(Table::FORUMS)->where('id', $id)->delete();
        } elseif ($id) {
            DB::table(Table::FORUMS)->where('id', $id)->update(['enabled' => false]);
        }

        $this->reset();
        app(Access::class)->reset();
    }

    /** Topics in this forum including trashed ones. */
    public function countTopics(int $forumId): int
    {
        return DB::table(Table::TOPICS)->where('forumId', $forumId)->count();
    }

    /** @param list<string> $uids in the new order, siblings only */
    public function reorder(array $uids): void
    {
        foreach (array_values($uids) as $i => $uid) {
            $forum = $this->getForumByUid((string) $uid);

            if ($forum !== null && $forum->sortOrder !== $i + 1) {
                ProjectConfig::set(self::CONFIG_KEY.'.'.$uid.'.sortOrder', $i + 1, 'Reorder forums');
            }
        }

        $this->reset();
    }

    /** @return array<string, array<string, mixed>> */
    public function rebuildProjectConfig(): array
    {
        $config = [];

        foreach ($this->getAllForums() as $forum) {
            $config[(string) $forum->uid] = $forum->getConfig();
        }

        return $config;
    }

    private function idByUid(string $uid): ?int
    {
        $id = DB::table(Table::FORUMS)->where('uid', $uid)->value('id');

        return $id === null ? null : (int) $id;
    }
}
