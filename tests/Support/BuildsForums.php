<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Tests\Support;

use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\UserPermissions;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\Reunion\Elements\Post;
use JustinHoltWeb\Reunion\Elements\Topic;
use JustinHoltWeb\Reunion\Models\Forum;
use JustinHoltWeb\Reunion\Models\Submission;
use JustinHoltWeb\Reunion\Reunion;
use JustinHoltWeb\Reunion\Services\Access;
use JustinHoltWeb\Reunion\Support\Table;
use RuntimeException;

/**
 * Forums, members and conversations, made through Reunion's and Craft's own services — the same
 * fixtures the Craft 5 integration checks used.
 */
trait BuildsForums
{
    protected function reunion(): Reunion
    {
        return Reunion::getInstance();
    }

    protected function admin(): User
    {
        $user = User::find()->admin()->status(null)->one();

        if (! $user instanceof User) {
            throw new RuntimeException('No admin user in the test install.');
        }

        return $user;
    }

    /**
     * An active, non-admin member with exactly these permissions.
     *
     * @param  list<string>  $permissions
     */
    protected function makeUser(string $username, array $permissions = []): User
    {
        $user = new User([
            'username' => $username,
            'email' => $username.'@example.test',
            'active' => true,
        ]);

        if (! Elements::saveElement($user)) {
            throw new RuntimeException('user: '.json_encode($user->errors()->getMessages()));
        }

        if ($permissions !== []) {
            UserPermissions::saveUserPermissions($user->id, $permissions);
        }

        $this->resetServices();

        return $this->freshUser($user->id);
    }

    /** @param list<string> $permissions */
    protected function permit(User $user, array $permissions): User
    {
        UserPermissions::saveUserPermissions($user->id, $permissions);
        $this->resetServices();

        return $this->freshUser($user->id);
    }

    protected function freshUser(int $id): User
    {
        $user = User::find()->id($id)->status(null)->one();

        if (! $user instanceof User) {
            throw new RuntimeException("No user {$id}.");
        }

        return $user;
    }

    /** @param array<string, mixed> $config */
    protected function makeForum(string $handle, array $config = []): Forum
    {
        $forum = new Forum;
        $forum->name = ucfirst($handle);
        $forum->handle = $handle;
        $forum->slug = strtolower($handle);

        foreach ($config as $key => $value) {
            $forum->$key = $value;
        }

        if ($forum->parentId !== null && $forum->parentUid === null) {
            $forum->parentUid = $this->reunion()->forums->getForumById($forum->parentId)?->uid;
        }

        if (! $this->reunion()->forums->saveForum($forum)) {
            throw new RuntimeException('forum: '.json_encode($forum->getErrors()));
        }

        $this->resetServices();

        return $this->reunion()->forums->getForumById($forum->id) ?? throw new RuntimeException("Forum {$handle} wasn't mirrored.");
    }

    /**
     * The tree the Craft 5 checks ran against:
     *
     *     cat (category) ─┬─ general ── sub
     *                     └─ other
     *     members (members-only)   private (restricted read + post)
     *     qa (questions)           news (announcements)
     *
     * with `mod` moderating `general` (and so `sub`), and `alice` permitted in `private`.
     *
     * @return array{alice: User, bob: User, mod: User, outsider: User, admin: User, category: Forum, general: Forum, sub: Forum, other: Forum, membersOnly: Forum, private: Forum, qa: Forum, announce: Forum}
     */
    protected function world(): array
    {
        // The install's own "Community" category and "General discussion" forum, empty, go first.
        foreach (['general', 'community'] as $handle) {
            $default = $this->reunion()->forums->getForumByHandle($handle);

            if ($default !== null) {
                $this->reunion()->forums->deleteForum($default);
            }
        }

        $this->resetServices();

        $category = $this->makeForum('cat', ['type' => Forum::TYPE_CATEGORY]);
        $general = $this->makeForum('general', ['parentId' => $category->id]);
        $sub = $this->makeForum('sub', ['parentId' => $general->id]);
        $other = $this->makeForum('other', ['parentId' => $category->id]);
        $membersOnly = $this->makeForum('members', ['readAccess' => Forum::READ_MEMBERS]);
        $private = $this->makeForum('private', ['readAccess' => Forum::READ_RESTRICTED, 'postAccess' => Forum::POST_RESTRICTED]);
        $qa = $this->makeForum('qa', ['isQuestion' => true]);
        $announce = $this->makeForum('news', ['postAccess' => Forum::POST_MODERATORS]);

        return [
            'alice' => $this->makeUser('alice', [Access::viewPermission($private), Access::postPermission($private)]),
            'bob' => $this->makeUser('bob'),
            'mod' => $this->makeUser('mod', [Access::moderatePermission($general)]),
            'outsider' => $this->makeUser('outsider'),
            'admin' => $this->admin(),
            'category' => $category,
            'general' => $general,
            'sub' => $sub,
            'other' => $other,
            'membersOnly' => $membersOnly,
            'private' => $private,
            'qa' => $qa,
            'announce' => $announce,
        ];
    }

    /** @param array<string, mixed> $extras */
    protected function start(User $user, Forum $forum, string $title, ?string $body = null, array $extras = []): Submission
    {
        // Unique by default: the same body twice in ten minutes is filed as a duplicate.
        $body ??= 'Opening post body '.uniqid('', true);

        return $this->reunion()->posting->startTopic($user, $forum, $title, $body, [], $extras);
    }

    protected function reply(User $user, Topic $topic, string $body): Submission
    {
        return $this->reunion()->posting->reply($user, $topic, $body);
    }

    protected function freshTopic(int $id): Topic
    {
        return Topic::find()->id($id)->status(null)->trashed(null)->one() ?? throw new RuntimeException("No topic {$id}.");
    }

    protected function freshPost(int $id): Post
    {
        return Post::find()->id($id)->status(null)->trashed(null)->one() ?? throw new RuntimeException("No post {$id}.");
    }

    /** @return array<string, mixed> */
    protected function forumRow(int $id): array
    {
        return (array) DB::table(Table::FORUMS)->where('id', $id)->first();
    }

    /** @return array<string, mixed> */
    protected function topicRow(int $id): array
    {
        return (array) DB::table(Table::TOPICS)->where('id', $id)->first();
    }

    /** @return array<string, mixed> */
    protected function postRow(int $id): array
    {
        return (array) DB::table(Table::POSTS)->where('id', $id)->first();
    }

    /** @return array<string, mixed> */
    protected function memberRow(int $id): array
    {
        $row = DB::table(Table::MEMBERS)->where('id', $id)->first();

        return $row === null ? ['postCount' => 0, 'topicCount' => 0] : (array) $row;
    }

    /** Every counter and pointer agrees with a recount from source. */
    protected function assertCountersAgree(): void
    {
        expect($this->reunion()->counters->audit())->toBe([]);
    }
}
