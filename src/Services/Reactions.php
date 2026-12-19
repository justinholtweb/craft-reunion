<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Services;

use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\Reunion\Elements\Post;
use JustinHoltWeb\Reunion\Models\Edition;
use JustinHoltWeb\Reunion\Reunion;
use JustinHoltWeb\Reunion\Support\Db as ReunionDb;
use JustinHoltWeb\Reunion\Support\Table;

/**
 * Reactions (Pro): one of each kind per member per post, toggled.
 *
 * `reactionCount` on the post moves by SQL arithmetic, and only when the insert or delete actually
 * changed a row — so a double click is one reaction, and the count cannot drift. On a downgrade,
 * existing reactions keep displaying; new ones cannot be added.
 */
class Reactions
{
    public function canReact(Post $post, ?User $user): bool
    {
        $plugin = Reunion::getInstance();

        return Edition::allowsReactions($plugin->isPro())
            && $user !== null
            && $post->authorId !== (int) $user->id
            && ! $plugin->members->isBanned($user)
            && $post->getIsLive()
            && $plugin->access->canViewPost($post, $user);
    }

    /** @return bool|null true = added, false = removed, null = not allowed */
    public function toggle(Post $post, User $user, string $reaction): ?bool
    {
        if (! $this->canReact($post, $user) || ! isset(Reunion::getInstance()->getSettings()->getReactionSet()[$reaction])) {
            return null;
        }

        $count = DB::connection()->getQueryGrammar()->wrap('reactionCount');

        $removed = DB::table(Table::REACTIONS)
            ->where('postId', $post->id)
            ->where('userId', $user->id)
            ->where('reaction', $reaction)
            ->delete();

        if ($removed > 0) {
            DB::table(Table::POSTS)->where('id', $post->id)
                ->update(['reactionCount' => DB::raw("CASE WHEN {$count} >= 1 THEN {$count} - 1 ELSE 0 END")]);

            return false;
        }

        $inserted = ReunionDb::insertOrIgnore(Table::REACTIONS, ['postId' => $post->id, 'userId' => $user->id, 'reaction' => $reaction]);

        if ($inserted === 0) {
            // Another request added it a moment ago.
            return true;
        }

        DB::table(Table::POSTS)->where('id', $post->id)->update(['reactionCount' => DB::raw("{$count} + 1")]);

        return true;
    }

    /**
     * Counts per reaction for a page of posts, and which the viewer gave.
     *
     * @param  array<Post>  $posts
     * @return array<int, array<string, array{count: int, mine: bool}>>
     */
    public function summaries(array $posts, ?User $viewer): array
    {
        $ids = array_values(array_map(static fn (Post $p) => (int) $p->id, array_filter($posts, static fn (Post $p) => $p->reactionCount > 0)));

        if ($ids === []) {
            return [];
        }

        $out = [];

        $rows = DB::table(Table::REACTIONS)
            ->select(['postId', 'reaction', DB::raw('COUNT(*) as n')])
            ->whereIn('postId', $ids)
            ->groupBy('postId', 'reaction')
            ->get();

        foreach ($rows as $row) {
            $out[(int) $row->postId][(string) $row->reaction] = ['count' => (int) $row->n, 'mine' => false];
        }

        if ($viewer !== null) {
            foreach (DB::table(Table::REACTIONS)->select(['postId', 'reaction'])->whereIn('postId', $ids)->where('userId', $viewer->id)->get() as $row) {
                if (isset($out[(int) $row->postId][(string) $row->reaction])) {
                    $out[(int) $row->postId][(string) $row->reaction]['mine'] = true;
                }
            }
        }

        return $out;
    }
}
