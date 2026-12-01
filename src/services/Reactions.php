<?php

declare(strict_types=1);

namespace justinholtweb\reunion\services;

use craft\base\Component;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use justinholtweb\reunion\elements\Post;
use justinholtweb\reunion\models\Edition;
use justinholtweb\reunion\Plugin;
use justinholtweb\reunion\records\Table;
use yii\db\Expression;
use yii\db\IntegrityException;

/**
 * Reactions (Pro): one of each kind per member per post, toggled.
 *
 * `reactionCount` on the post moves by SQL arithmetic, and only when the insert or delete actually
 * changed a row — so a double click is one reaction, and the count cannot drift. On a downgrade,
 * existing reactions keep displaying; new ones cannot be added.
 */
class Reactions extends Component
{
    public function canReact(Post $post, ?User $user): bool
    {
        $plugin = Plugin::getInstance();

        return Edition::allowsReactions($plugin->isPro())
            && $user !== null
            && $post->authorId !== (int)$user->id
            && !$plugin->members->isBanned($user)
            && $post->getIsLive()
            && $plugin->access->canViewPost($post, $user);
    }

    /** @return bool|null true = added, false = removed, null = not allowed */
    public function toggle(Post $post, User $user, string $reaction): ?bool
    {
        if (!$this->canReact($post, $user) || !isset(Plugin::getInstance()->getSettings()->getReactionSet()[$reaction])) {
            return null;
        }

        $removed = Db::delete(Table::REACTIONS, ['postId' => $post->id, 'userId' => $user->id, 'reaction' => $reaction]);

        if ($removed > 0) {
            Db::update(Table::POSTS, ['reactionCount' => new Expression('CASE WHEN [[reactionCount]] >= 1 THEN [[reactionCount]] - 1 ELSE 0 END')], ['id' => $post->id], [], false);

            return false;
        }

        try {
            Db::insert(Table::REACTIONS, ['postId' => $post->id, 'userId' => $user->id, 'reaction' => $reaction]);
        } catch (IntegrityException) {
            return true;
        }

        Db::update(Table::POSTS, ['reactionCount' => new Expression('[[reactionCount]] + 1')], ['id' => $post->id], [], false);

        return true;
    }

    /**
     * Counts per reaction for a page of posts, and which the viewer gave.
     *
     * @param Post[] $posts
     * @return array<int, array<string, array{count: int, mine: bool}>>
     */
    public function summaries(array $posts, ?User $viewer): array
    {
        $ids = array_map(static fn(Post $p) => (int)$p->id, array_filter($posts, static fn(Post $p) => $p->reactionCount > 0));

        if ($ids === []) {
            return [];
        }

        $out = [];

        foreach ((new Query())->select(['postId', 'reaction', 'n' => 'COUNT(*)'])->from(Table::REACTIONS)->where(['postId' => $ids])->groupBy(['postId', 'reaction'])->all() as $row) {
            $out[(int)$row['postId']][(string)$row['reaction']] = ['count' => (int)$row['n'], 'mine' => false];
        }

        if ($viewer !== null) {
            foreach ((new Query())->select(['postId', 'reaction'])->from(Table::REACTIONS)->where(['postId' => $ids, 'userId' => $viewer->id])->all() as $row) {
                if (isset($out[(int)$row['postId']][(string)$row['reaction']])) {
                    $out[(int)$row['postId']][(string)$row['reaction']]['mine'] = true;
                }
            }
        }

        return $out;
    }
}
