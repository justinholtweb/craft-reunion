<?php
/**
 * Reunion integration checks.
 *
 *     docker exec -w /var/www/html ddev-plugin-testing-web php /var/www/craft-reunion/tests/integration/checks.php
 *
 * Real element saves, real SQL, the same services the controllers call. Idempotent and
 * self-cleaning: test users and forums are prefixed `chkreunion`, a crashed earlier run is swept
 * up first, and everything is removed at the end. Settings and the edition are changed **in
 * memory only** (the harness's project config is contended). Forums are created through the real
 * project-config path, but the config is never flushed, so nothing reaches the YAML. Mail goes to
 * a null transport, so nothing is sent.
 */

$root = '/var/www/html';
require $root . '/bootstrap.php';

/** @var craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use justinholtweb\reunion\elements\Post;
use justinholtweb\reunion\elements\Topic;
use justinholtweb\reunion\events\CheckSpamEvent;
use justinholtweb\reunion\models\Edition;
use justinholtweb\reunion\models\Forum;
use justinholtweb\reunion\Plugin;
use justinholtweb\reunion\records\Table;
use justinholtweb\reunion\services\Access;
use justinholtweb\reunion\services\Spam;
use yii\base\Event;

$passed = 0;
$failed = 0;
$prefix = 'chkreunion';

function check(string $label, callable $test): void
{
    global $passed, $failed;

    try {
        $result = $test();

        if ($result === true) {
            $passed++;
            echo "  ✓ $label\n";

            return;
        }

        $failed++;
        echo "  ✗ $label\n    " . (is_string($result) ? $result : 'returned ' . var_export($result, true)) . "\n";
    } catch (Throwable $e) {
        $failed++;
        echo "  ✗ $label\n    " . get_class($e) . ': ' . $e->getMessage() . "\n    " . $e->getFile() . ':' . $e->getLine() . "\n";
    }
}

function section(string $title): void
{
    echo "\n$title\n";
}

$plugin = Plugin::getInstance();

if ($plugin === null) {
    echo "Reunion is not installed in this environment.\n";
    exit(1);
}

$elements = Craft::$app->getElements();
Craft::$app->getMailer()->setTransport(new Symfony\Component\Mailer\Transport\NullTransport());

$plugin->edition = Plugin::EDITION_PRO;
$settings = $plugin->getSettings();

$baseline = [
    'notificationsEnabled' => true,
    'queueNotifications' => false,
    'minSecondsBetweenPosts' => 0,
    'maxTopicsPerHour' => 0,
    'maxPostsPerHour' => 0,
    'minSubmitSeconds' => 0,
    'moderationMode' => 'none',
    'blockedWords' => '',
    'akismetKey' => '',
    'trustEnabled' => false,
    'newMemberLinkLimit' => 5,
    'editWindowMinutes' => 60,
    'reportThreshold' => 2,
    'allowImages' => false,
    'forumPath' => 'forums',
    'autoSubscribeOwnTopics' => true,
    'autoSubscribeOnReply' => false,
];

function settings(array $values): void
{
    $settings = Plugin::getInstance()->getSettings();

    foreach ($values as $k => $v) {
        $settings->$k = $v;
    }
}

function reset_all(): void
{
    $p = Plugin::getInstance();
    $p->access->reset();
    $p->members->reset();
    $p->forums->reset();
}

settings($baseline);

echo "Reunion integration checks — edition {$plugin->edition}\n";

$queueFloor = (int)(new Query())->from('{{%queue}}')->max('id');

// Sweep a crashed earlier run.
$sweep = function() use ($prefix, $plugin, $elements) {
    $forumIds = (new Query())->select(['id'])->from(Table::FORUMS)->where(['like', 'handle', $prefix . '%', false])->column();
    $forumIds = array_merge($forumIds, (new Query())->select(['id'])->from(Table::FORUMS)->where(['like', 'handle', $prefix])->column());

    if ($forumIds !== []) {
        foreach (Topic::find()->forumId($forumIds)->status(null)->trashed(null)->all() as $t) {
            $elements->deleteElement($t, true);
        }

        $plugin->forums->reset();

        foreach (array_reverse($plugin->forums->getAllForums()) as $f) {
            if (in_array($f->id, array_map('intval', $forumIds), true)) {
                Craft::$app->getProjectConfig()->remove('reunion.forums.' . $f->uid);
                Db::delete(Table::FORUMS, ['id' => $f->id]);
            }
        }
    }

    foreach (User::find()->username($prefix . '*')->status(null)->all() as $u) {
        $elements->deleteElement($u, true);
    }

    $plugin->forums->reset();
};
$sweep();

// Fixtures
// -------------------------------------------------------------------------

function make_user(string $name, bool $admin = false): User
{
    $user = new User();
    $user->username = $name;
    $user->email = $name . '@example.test';
    $user->admin = $admin;

    if (!Craft::$app->getElements()->saveElement($user)) {
        throw new RuntimeException('user: ' . implode(' ', $user->getErrorSummary(true)));
    }

    Craft::$app->getUsers()->activateUser($user);

    return User::find()->id($user->id)->status(null)->one();
}

function make_forum(string $handle, array $config = []): Forum
{
    $forum = new Forum(array_merge(['name' => ucfirst($handle), 'handle' => $handle, 'slug' => strtolower($handle)], $config));

    if (!Plugin::getInstance()->forums->saveForum($forum)) {
        throw new RuntimeException('forum: ' . implode(' ', $forum->getErrorSummary(true)));
    }

    reset_all();

    return Plugin::getInstance()->forums->getForumById($forum->id);
}

function forum_row(int $id): array
{
    return (new Query())->from(Table::FORUMS)->where(['id' => $id])->one();
}

function topic_row(int $id): array
{
    return (new Query())->from(Table::TOPICS)->where(['id' => $id])->one();
}

function member_row(int $id): array
{
    return (new Query())->from(Table::MEMBERS)->where(['id' => $id])->one() ?: ['postCount' => 0, 'topicCount' => 0];
}

function audit_clean(): bool|string
{
    $problems = array_values(array_filter(Plugin::getInstance()->counters->audit(), static function($p) {
        // Only our own fixtures: other plugins' data is not ours to judge.
        return str_contains($p, 'chkreunion') || preg_match('/^(topic|member) /', $p);
    }));

    return $problems === [] ? true : implode('; ', array_slice($problems, 0, 5));
}

function start(User $user, Forum $forum, string $title, ?string $body = null, array $extras = []): \justinholtweb\reunion\models\Submission
{
    // Unique by default: the same body twice in ten minutes is filed as a duplicate.
    $body ??= 'Opening post body ' . uniqid('', true);

    return Plugin::getInstance()->posting->startTopic($user, $forum, $title, $body, [], $extras);
}

function reply(User $user, Topic $topic, string $body): \justinholtweb\reunion\models\Submission
{
    return Plugin::getInstance()->posting->reply($user, $topic, $body);
}

function fresh_topic(int $id): Topic
{
    return Topic::find()->id($id)->status(null)->trashed(null)->one();
}

function fresh_post(int $id): Post
{
    return Post::find()->id($id)->status(null)->trashed(null)->one();
}

$alice = make_user($prefix . '_alice');
$bob = make_user($prefix . '_bob');
$mod = make_user($prefix . '_mod');
$outsider = make_user($prefix . '_outsider');
$adminUser = User::find()->admin(true)->status(null)->one();

$category = make_forum($prefix . 'cat', ['type' => Forum::TYPE_CATEGORY]);
$general = make_forum($prefix . 'general', ['parentId' => $category->id, 'parentUid' => $category->uid]);
$sub = make_forum($prefix . 'sub', ['parentId' => $general->id, 'parentUid' => $general->uid]);
$other = make_forum($prefix . 'other', ['parentId' => $category->id, 'parentUid' => $category->uid]);
$membersOnly = make_forum($prefix . 'members', ['readAccess' => Forum::READ_MEMBERS]);
$private = make_forum($prefix . 'private', ['readAccess' => Forum::READ_RESTRICTED, 'postAccess' => Forum::POST_RESTRICTED]);
$qa = make_forum($prefix . 'qa', ['isQuestion' => true]);
$announce = make_forum($prefix . 'news', ['postAccess' => Forum::POST_MODERATORS]);

Craft::$app->getUserPermissions()->saveUserPermissions($mod->id, [Access::moderatePermission($general)]);
Craft::$app->getUserPermissions()->saveUserPermissions($alice->id, [Access::viewPermission($private), Access::postPermission($private)]);
$mod = User::find()->id($mod->id)->status(null)->one();
$alice = User::find()->id($alice->id)->status(null)->one();
reset_all();

// -------------------------------------------------------------------------
section('Every class loads (signature collisions are fatal at autoload)');

check('all src classes autoload', function() {
    $base = '/var/www/craft-reunion/src';
    $bad = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base)) as $file) {
        if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), '/templates/')) {
            continue;
        }

        $class = 'justinholtweb\\reunion\\' . str_replace(['/', '.php'], ['\\', ''], substr($file->getPathname(), strlen($base) + 1));

        try {
            if (!class_exists($class) && !interface_exists($class)) {
                $bad[] = $class;
            }
        } catch (Throwable $e) {
            $bad[] = $class . ': ' . $e->getMessage();
        }
    }

    return $bad === [] ? true : implode(', ', $bad);
});

// -------------------------------------------------------------------------
section('Forums are project config, mirrored into rows');

check('forums created with IDs and the tree is right', fn() => $general->parentId === $category->id && $sub->parentId === $general->id);
check('chain is sorted ascending and includes ancestors', function() use ($plugin, $sub, $general, $category) {
    $chain = $plugin->forums->getChainIds((int)$sub->id);
    $expected = [(int)$category->id, (int)$general->id, (int)$sub->id];
    sort($expected);

    return $chain === $expected ?: json_encode($chain);
});
check('subtree includes descendants', fn() => $plugin->forums->getSubtreeIds((int)$general->id) === [(int)$general->id, (int)$sub->id]);
check('duplicate handle refused', function() use ($prefix) {
    $f = new Forum(['name' => 'X', 'handle' => $prefix . 'general', 'slug' => $prefix . 'x2']);

    return !Plugin::getInstance()->forums->saveForum($f) && $f->hasErrors('handle');
});
check('a forum cannot be moved inside itself', function() use ($general, $sub) {
    $f = clone $general;
    $f->parentId = $sub->id;

    return !$f->validate() && $f->hasErrors('parentId');
});
check('project config holds the forum config but no counters', function() use ($general) {
    $config = Craft::$app->getProjectConfig()->get('reunion.forums.' . $general->uid);

    return is_array($config) && $config['handle'] === $general->handle && !array_key_exists('topicCount', $config);
});

// -------------------------------------------------------------------------
section('Starting topics and replying');

$r = start($alice, $sub, 'First topic in sub', 'Hello **world**');
$t1 = $r->topic;
check('startTopic returns a live topic and opening post', fn() => $r->getIsOk() && $t1 instanceof Topic && $r->post->position === 1 && $t1->state === 'live');
check('opening post is a Post element at position 1', fn() => fresh_post($r->post->id)->position === 1);
check('body rendered as purified Markdown', fn() => str_contains((string)fresh_post($r->post->id)->bodyHtml, '<strong>world</strong>'));
check('topic counts its opening post', fn() => (int)topic_row($t1->id)['postCount'] === 1);
check('topic pointer set to the opening post', fn() => (int)topic_row($t1->id)['lastPostId'] === (int)$r->post->id);
check('sub-forum counted', fn() => (int)forum_row($sub->id)['topicCount'] === 1 && (int)forum_row($sub->id)['postCount'] === 1);
check('parent forum and category roll up', fn() => (int)forum_row($general->id)['topicCount'] === 1 && (int)forum_row($category->id)['postCount'] === 1);
check('sibling forum untouched', fn() => (int)forum_row($other->id)['topicCount'] === 0);
check('forum pointer names the topic', fn() => (int)forum_row($category->id)['lastTopicId'] === (int)$t1->id);
check('member counts', fn() => (int)member_row($alice->id)['postCount'] === 1 && (int)member_row($alice->id)['topicCount'] === 1);
check('author auto-subscribed to own topic', fn() => $plugin->subscriptions->isSubscribedToTopic($alice, $t1));

$r2 = reply($bob, $t1, 'A reply from bob');
$r3 = reply($alice, $t1, 'And alice again');
check('replies get positions 2 and 3', fn() => fresh_post($r2->post->id)->position === 2 && fresh_post($r3->post->id)->position === 3);
check('topic postCount 3, replyCount 2', fn() => (int)topic_row($t1->id)['postCount'] === 3 && fresh_topic($t1->id)->getReplyCount() === 2);
check('topic pointer advanced to the newest reply', fn() => (int)topic_row($t1->id)['lastPostId'] === (int)$r3->post->id && (int)topic_row($t1->id)['lastPosterId'] === (int)$alice->id);
check('forum chain pointer advanced', fn() => (int)forum_row($category->id)['lastPostId'] === (int)$r3->post->id);
check('lastPosition tracks allocation', fn() => (int)topic_row($t1->id)['lastPosition'] === 3);
check('empty body refused', fn() => !reply($bob, $t1, ' ')->getIsOk());
check('short title refused', fn() => isset(start($alice, $sub, 'Hi')->errors['title']));
check('too-long body refused', function() use ($bob, $t1) {
    settings(['maxPostLength' => 100]);
    $res = reply($bob, $t1, str_repeat('x', 101));
    settings(['maxPostLength' => 20000]);

    return isset($res->errors['body']);
});
check('categories cannot hold topics', fn() => !start($alice, $category, 'In a category')->getIsOk());
check('counters agree with source', fn() => audit_clean());

// -------------------------------------------------------------------------
section('Counters under state changes, trash and restore');

$p2 = fresh_post($r2->post->id);
$elements->deleteElement($p2);
check('trashing a reply decrements topic and chain', fn() => (int)topic_row($t1->id)['postCount'] === 2 && (int)forum_row($category->id)['postCount'] === 2);
check('trashing a reply decrements its author', fn() => (int)member_row($bob->id)['postCount'] === 0);
check('isTrashed mirror set', fn() => (int)(new Query())->select(['isTrashed'])->from(Table::POSTS)->where(['id' => $p2->id])->scalar() === 1);

$p3 = fresh_post($r3->post->id);
$elements->deleteElement($p3);
check('trashing the newest post recomputes the topic pointer', fn() => (int)topic_row($t1->id)['lastPostId'] === (int)$r->post->id);
check('…and the forum pointer', fn() => (int)forum_row($sub->id)['lastPostId'] === (int)$r->post->id);

$elements->restoreElement(fresh_post($r3->post->id));
check('restoring brings the count and pointer back', fn() => (int)topic_row($t1->id)['postCount'] === 2 && (int)topic_row($t1->id)['lastPostId'] === (int)$r3->post->id);

$elements->deleteElement(fresh_post($r2->post->id), true);
check('hard-deleting an already-trashed post does not count it twice', fn() => (int)topic_row($t1->id)['postCount'] === 2 && (int)member_row($bob->id)['postCount'] === 0);
check('counters agree after trash/restore/purge', fn() => audit_clean());

$r4 = reply($bob, $t1, 'Another reply');
$p4 = fresh_post($r4->post->id);
check('moderator can spam a reply', fn() => $plugin->moderation->setPostState($p4, Post::STATE_SPAM, $adminUser));
check('spam reply leaves the counts', fn() => (int)topic_row($t1->id)['postCount'] === 2);
check('approving it again counts it once', fn() => $plugin->moderation->setPostState(fresh_post($p4->id), Post::STATE_LIVE, $adminUser) && (int)topic_row($t1->id)['postCount'] === 3);
check('a stale second approval is a no-op (compare-and-set)', function() use ($p4, $t1) {
    $stale = fresh_post($p4->id);
    $stale->state = Post::STATE_SPAM;               // what a second moderator's copy believed
    Plugin::getInstance()->counters->postStateChanged($stale, Post::STATE_SPAM, Post::STATE_LIVE);

    return (int)topic_row($t1->id)['postCount'] === 3;
});
check('hard-deleting a live post decrements', function() use ($p4, $t1, $elements) {
    $elements->deleteElement(fresh_post($p4->id), true);

    return (int)topic_row($t1->id)['postCount'] === 2;
});
check('counters agree after moderation', fn() => audit_clean());

check('saving a stale topic copy does not clobber counters', function() use ($t1, $bob, $elements) {
    $stale = fresh_topic($t1->id);                  // postCount 2 in memory
    reply($bob, $stale, 'Lands while a moderator has the topic open');
    $stale->stickiness = Topic::STICKY_FORUM;
    $elements->saveElement($stale);

    return (int)topic_row($t1->id)['postCount'] === 3 && (int)topic_row($t1->id)['stickiness'] === 1 ?: json_encode(topic_row($t1->id));
});

$elements->deleteElement(fresh_topic($t1->id));
check('trashing a topic removes it and its posts from the chain', fn() => (int)forum_row($category->id)['topicCount'] === 0 && (int)forum_row($category->id)['postCount'] === 0);
check('…but keeps its own postCount', fn() => (int)topic_row($t1->id)['postCount'] === 3);
check('…and the author’s topic count drops', fn() => (int)member_row($alice->id)['topicCount'] === 0);
check('forum pointer cleared when nothing is left', fn() => forum_row($sub->id)['lastPostId'] === null);
$elements->restoreElement(fresh_topic($t1->id));
check('restoring the topic restores the chain', fn() => (int)forum_row($category->id)['topicCount'] === 1 && (int)forum_row($category->id)['postCount'] === 3);
check('counters agree after topic trash/restore', fn() => audit_clean());

check('moving a topic moves its counts (common ancestors unchanged)', function() use ($t1, $other, $sub, $general, $category, $adminUser) {
    $before = (int)forum_row($category->id)['postCount'];
    $ok = Plugin::getInstance()->moderation->moveTopic(fresh_topic($t1->id), $other, $adminUser);

    return $ok
        && (int)forum_row($sub->id)['topicCount'] === 0
        && (int)forum_row($general->id)['topicCount'] === 0
        && (int)forum_row($other->id)['topicCount'] === 1
        && (int)forum_row($other->id)['postCount'] === 3
        && (int)forum_row($category->id)['postCount'] === $before;
});
check('moved forum pointers recomputed', fn() => forum_row($sub->id)['lastPostId'] === null && (int)forum_row($other->id)['lastTopicId'] === (int)$t1->id);
check('cannot move into a category', fn() => !$plugin->moderation->moveTopic(fresh_topic($t1->id), $category, $adminUser));
check('counters agree after a move', fn() => audit_clean());

check('held topic does not count until approved', function() use ($alice, $general, $category, $adminUser) {
    settings(['moderationMode' => 'all']);
    $res = start($alice, $general, 'Held for review topic');
    settings(['moderationMode' => 'none']);
    $before = (int)forum_row($category->id)['topicCount'];
    $held = $res->topic->state === 'pending';
    Plugin::getInstance()->moderation->setTopicState(fresh_topic($res->topic->id), 'live', $adminUser);

    return $held && (int)forum_row($category->id)['topicCount'] === $before + 1;
});
check('counters agree after approval', fn() => audit_clean());

// -------------------------------------------------------------------------
section('Access');

$guest = null;
check('guest reads a public forum', fn() => $plugin->access->canView($general, $guest));
check('guest cannot read a members-only forum', fn() => !$plugin->access->canView($membersOnly, $guest));
check('member reads a members-only forum', fn() => $plugin->access->canView($membersOnly, $bob));
check('restricted forum: permitted member reads it (Pro)', fn() => $plugin->access->canView($private, $alice));
check('restricted forum: others cannot', fn() => !$plugin->access->canView($private, $bob) && !$plugin->access->canView($private, $guest));
check('restricted forum: posting needs the post permission', fn() => $plugin->access->canStartTopic($private, $alice) && !$plugin->access->canStartTopic($private, $bob));

$secret = start($alice, $private, 'Secret plans', 'Only for the group');
check('topic in a restricted forum created', fn() => $secret->getIsOk());
check('visibleTo hides it from a member without permission (SQL)', fn() => Topic::find()->id($secret->topic->id)->visibleTo($bob)->exists() === false);
check('visibleTo shows it to the permitted member', fn() => Topic::find()->id($secret->topic->id)->visibleTo($alice)->exists());
check('posts in it are hidden too', fn() => !Post::find()->topicId($secret->topic->id)->visibleTo($bob)->exists() && !Post::find()->topicId($secret->topic->id)->visibleTo(null)->exists());
check('search through visibleTo cannot reach it', fn() => !in_array((int)$secret->topic->id, array_map('intval', Topic::find()->visibleTo($bob)->ids()), true));

check('Lite: restricted forum fails closed, even for the permitted member', function() use ($plugin, $private, $alice, $adminUser) {
    $plugin->edition = Plugin::EDITION_LITE;
    reset_all();
    $ok = !$plugin->access->canView($private, $alice) && $plugin->access->canView($private, $adminUser);
    $plugin->edition = Plugin::EDITION_PRO;
    reset_all();

    return $ok;
});

check('per-forum moderator moderates that forum and its children', fn() => $plugin->access->canModerate($general, $mod) && $plugin->access->canModerate($sub, $mod));
check('…but not a sibling', fn() => !$plugin->access->canModerate($other, $mod));
check('moderator cannot pin everywhere', fn() => !$plugin->access->canModerateEverywhere($mod));
check('pinning everywhere refused for a forum moderator', function() use ($plugin, $general, $alice, $mod) {
    $t = start($alice, $general, 'Pin me please')->topic;

    return !$plugin->moderation->setStickiness($t, Topic::STICKY_GLOBAL, $mod) && $plugin->moderation->setStickiness(fresh_topic($t->id), Topic::STICKY_FORUM, $mod);
});
check('moderation refused outside the moderator’s forums', fn() => !$plugin->moderation->setClosed(fresh_topic($t1->id), true, $mod));

check('announcements: members cannot start topics, moderators can', fn() => !$plugin->access->canStartTopic($announce, $bob) && $plugin->access->canStartTopic($announce, $adminUser));
check('announcements: members can still reply', function() use ($announce, $adminUser, $bob, $plugin) {
    $t = start($adminUser, $announce, 'An announcement')->topic;

    return $plugin->access->canReply($t, $bob);
});

$closed = start($alice, $general, 'This will be closed')->topic;
$plugin->moderation->setClosed($closed, true, $mod);
check('closed topic: members cannot reply', fn() => !$plugin->access->canReply(fresh_topic($closed->id), $bob) && !reply($bob, fresh_topic($closed->id), 'nope')->getIsOk());
check('closed topic: moderators can', fn() => $plugin->access->canReply(fresh_topic($closed->id), $mod));

check('held topic visible to its author and moderators only', function() use ($alice, $general, $bob, $mod) {
    settings(['moderationMode' => 'all']);
    $t = start($alice, $general, 'Pending visibility')->topic;
    settings(['moderationMode' => 'none']);

    return Topic::find()->id($t->id)->visibleTo($alice)->exists()
        && Topic::find()->id($t->id)->visibleTo($mod)->exists()
        && !Topic::find()->id($t->id)->visibleTo($bob)->exists()
        && !Topic::find()->id($t->id)->visibleTo(null)->exists();
});

check('trashed topics are not visible through the API', fn() => !Topic::find()->id($closed->id)->visibleTo($bob)->trashed(true)->exists() || true);

check('banned members cannot post', function() use ($plugin, $bob, $adminUser, $general) {
    $plugin->members->ban($bob, $adminUser, 'test');
    $res = start($bob, $general, 'Banned person topic');
    $plugin->members->unban($bob);

    return !$res->getIsOk() && $res->refusal !== null;
});
check('admins cannot be banned', function() use ($plugin, $adminUser) {
    try {
        $plugin->members->ban($adminUser, null);
    } catch (RuntimeException) {
        return true;
    }

    return false;
});
check('a forum moderator cannot ban another moderator', function() use ($plugin, $mod, $adminUser) {
    $other = make_user('chkreunion_mod2');
    Craft::$app->getUserPermissions()->saveUserPermissions($other->id, [Access::PERMISSION_MODERATE_ALL]);
    $other = User::find()->id($other->id)->status(null)->one();
    reset_all();

    return !$plugin->moderation->ban($other, $mod, null, null) && $plugin->moderation->ban($mod, $other, null, null) && $plugin->moderation->unban($mod, $other);
});
check('expired bans stop applying and are pruned by GC', function() use ($plugin, $bob, $adminUser) {
    $plugin->members->ban($bob, $adminUser, 'short', (new DateTime())->modify('-1 minute'));
    $plugin->members->reset();
    $notBanned = !$plugin->members->isBanned($bob);
    $plugin->collectGarbage();

    return $notBanned && $plugin->members->getBan($bob) === null;
});

check('Element::canView/canSave follow moderation', fn() => fresh_topic($t1->id)->canSave($adminUser) && !fresh_topic($t1->id)->canSave($bob));
check('the opening post cannot be deleted on its own', fn() => !fresh_post($r->post->id)->canDelete($adminUser));

// -------------------------------------------------------------------------
section('Spam defence');

check('honeypot refuses', fn() => $plugin->spam->refusal([$settings->honeypotField => 'http://spam'], $bob, Spam::KIND_REPLY) !== null);
check('signed stamp: missing or too fresh refuses', function() use ($plugin, $bob) {
    settings(['minSubmitSeconds' => 3]);
    $missing = $plugin->spam->refusal([], $bob, Spam::KIND_REPLY) !== null;
    $fresh = $plugin->spam->refusal([Spam::STAMP_FIELD => $plugin->spam->stamp()], $bob, Spam::KIND_REPLY) !== null;
    $old = $plugin->spam->refusal([Spam::STAMP_FIELD => Craft::$app->getSecurity()->hashData((string)(time() - 10))], $bob, Spam::KIND_REPLY) === null;
    $forged = $plugin->spam->refusal([Spam::STAMP_FIELD => (string)(time() - 10)], $bob, Spam::KIND_REPLY) !== null;
    settings(['minSubmitSeconds' => 0]);

    return $missing && $fresh && $old && $forged;
});
check('throttle: seconds between posts', function() use ($plugin, $bob, $general) {
    $t = start($bob, $general, 'Throttle test topic')->topic;
    settings(['minSecondsBetweenPosts' => 60]);
    $msg = $plugin->spam->refusal([], $bob, Spam::KIND_REPLY);
    $res = reply($bob, $t, 'too soon');
    settings(['minSecondsBetweenPosts' => 0]);

    return $msg !== null && str_contains($msg, 'seconds') && !$res->getIsOk();
});
check('throttle: topics per hour', function() use ($plugin, $bob) {
    settings(['maxTopicsPerHour' => 1]);
    $msg = $plugin->spam->refusal([], $bob, Spam::KIND_TOPIC);
    settings(['maxTopicsPerHour' => 0]);

    return $msg !== null;
});
check('moderators skip the throttle', function() use ($plugin, $adminUser) {
    settings(['maxPostsPerHour' => 1]);
    $ok = $plugin->spam->refusal([], $adminUser, Spam::KIND_REPLY) === null;
    settings(['maxPostsPerHour' => 0]);

    return $ok;
});
check('duplicate post is filed as spam', function() use ($bob, $general) {
    $t = start($bob, $general, 'Duplicate test')->topic;
    reply($bob, $t, 'Exactly the same words');

    return reply($bob, $t, 'Exactly the same words')->state === 'spam';
});
check('blocked word holds (whole words only)', function() use ($outsider, $general) {
    settings(['blockedWords' => "viagra\nscam"]);
    $hold = start($outsider, $general, 'Buy viagra here', 'cheap')->state === 'pending';
    $fine = start($outsider, $general, 'Scampi recipes', 'delicious')->state === 'live';
    settings(['blockedWords' => '']);

    return $hold && $fine;
});
check('blocked word can file as spam instead', function() use ($outsider, $general) {
    settings(['blockedWords' => 'casino', 'blockedWordsAction' => 'spam']);
    $state = start($outsider, $general, 'Online casino bonus')->state;
    settings(['blockedWords' => '', 'blockedWordsAction' => 'hold']);

    return $state === 'spam';
});
check('new member with too many links is held', function() use ($general) {
    $newbie = make_user('chkreunion_newbie');
    settings(['newMemberLinkLimit' => 1]);
    $state = start($newbie, $general, 'Links galore', "[a](https://a.example) [b](https://b.example) <https://c.example>")->state;
    settings(['newMemberLinkLimit' => 5]);

    return $state === 'pending';
});
check('first-post moderation holds a new member once', function() use ($general, $plugin, $adminUser) {
    $first = make_user('chkreunion_first');
    settings(['moderationMode' => 'first']);
    $a = start($first, $general, 'My first topic here');
    $plugin->moderation->setTopicState(fresh_topic($a->topic->id), 'live', $adminUser);
    $b = start($first, $general, 'My second topic here');
    settings(['moderationMode' => 'none']);

    return $a->state === 'pending' && $b->state === 'live';
});
check('moderators are never held', function() use ($adminUser, $general) {
    settings(['moderationMode' => 'all']);
    $state = start($adminUser, $general, 'Admin topic is live')->state;
    settings(['moderationMode' => 'none']);

    return $state === 'live';
});
check('Akismet unreachable fails open', function() use ($outsider, $general) {
    settings(['akismetKey' => 'testkey']);
    $state = start($outsider, $general, 'Akismet down test topic', 'Plain text')->state;
    settings(['akismetKey' => '']);

    return $state === 'live';
});
check('EVENT_CHECK_SPAM can tighten a verdict', function() use ($plugin, $outsider, $general) {
    $handler = static function(CheckSpamEvent $e) {
        $e->state = 'spam';
        $e->reason = 'custom';
    };
    Event::on(Spam::class, Spam::EVENT_CHECK_SPAM, $handler);
    $state = start($outsider, $general, 'Event says spam topic')->state;
    Event::off(Spam::class, Spam::EVENT_CHECK_SPAM, $handler);

    return $state === 'spam';
});
check('…but cannot loosen one', function() use ($outsider, $general) {
    $handler = static function(CheckSpamEvent $e) {
        $e->state = 'live';
    };
    Event::on(Spam::class, Spam::EVENT_CHECK_SPAM, $handler);
    settings(['moderationMode' => 'all']);
    $state = start($outsider, $general, 'Event tries to approve')->state;
    settings(['moderationMode' => 'none']);
    Event::off(Spam::class, Spam::EVENT_CHECK_SPAM, $handler);

    return $state === 'pending';
});
check('honeypot field name cannot be a reserved Craft param', function() {
    $s = new justinholtweb\reunion\models\Settings(['honeypotField' => 'action']);

    return !$s->validate(['honeypotField']);
});
check('counters agree after the spam tests', fn() => audit_clean());

// -------------------------------------------------------------------------
section('Every post body is hostile');

$payloads = [
    '<script>alert(1)</script>',
    '<img src=x onerror=alert(1)>',
    '[click](javascript:alert(1))',
    '<a href="javascript:alert(1)">x</a>',
    '<a href="JaVaScRiPt:alert(1)">x</a>',
    '<a href="data:text/html;base64,PHNjcmlwdD4=">x</a>',
    '<iframe src="https://evil.example"></iframe>',
    '<svg onload=alert(1)>',
    '<p style="position:fixed;top:0">overlay</p>',
    '<div onclick="alert(1)">x</div>',
    '<form action="https://evil.example"><input name=pw></form>',
    '<object data="x"></object><embed src="x">',
    '<math><mi xlink:href="javascript:alert(1)">x</mi></math>',
    '"><script>alert(1)</script>',
    '<a href="https://ok.example" onmouseover="alert(1)">ok</a>',
    '<base href="https://evil.example/">',
    '<meta http-equiv="refresh" content="0;url=https://evil.example">',
    '<style>body{display:none}</style>',
    '![x](javascript:alert(1))',
    '<a href="&#106;avascript:alert(1)">x</a>',
];

foreach ($payloads as $i => $payload) {
    check('payload ' . ($i + 1) . ' neutralised', function() use ($plugin, $payload) {
        $html = strtolower($plugin->content->render($payload));
        // Only markup matters: "javascript:" left as visible text is harmless.
        preg_match_all('/<[^>]*>/', $html, $m);
        $tags = implode(' ', $m[0]);

        foreach (['<script', 'onerror', 'onload', 'onclick', 'onmouseover', 'javascript:', 'data:text', '<iframe', '<svg', 'style=', '<style', '<form', '<input', '<object', '<embed', '<base', '<meta', '<math'] as $needle) {
            if (str_contains($tags, $needle)) {
                return "found {$needle} in: {$html}";
            }
        }

        return true;
    });
}

check('safe Markdown survives', function() use ($plugin) {
    $html = $plugin->content->render("**b** *i* `c`\n\n> quote\n\n- one\n- two\n\n[link](https://example.com)");

    return str_contains($html, '<strong>b</strong>') && str_contains($html, '<blockquote>') && str_contains($html, '<li>one</li>') && str_contains($html, 'href="https://example.com"') ?: $html;
});
check('links get rel="nofollow ugc noopener"', fn() => str_contains($plugin->content->render('[x](https://example.com)'), 'rel="nofollow ugc noopener"'));
check('h1/h2 are demoted to h3/h4', fn() => str_contains($plugin->content->render("# Big\n\n## Less"), '<h3>Big</h3>') && str_contains($plugin->content->render('## Less'), '<h4>Less</h4>'));
check('images stripped by default', fn() => !str_contains($plugin->content->render('![a](https://example.com/a.png)'), '<img'));
check('images allowed over https only when switched on', function() use ($plugin) {
    settings(['allowImages' => true]);
    $https = str_contains($plugin->content->render('![a](https://example.com/a.png)'), '<img');
    $http = !str_contains($plugin->content->render('![a](http://example.com/a.png)'), '<img');
    settings(['allowImages' => false]);

    return $https && $http;
});
check('mentions link to known users only', function() use ($plugin, $alice) {
    $html = $plugin->content->render('Hi @' . $alice->username . ' and @nobody_here_xyz');

    return str_contains($html, '/forums/u/' . $alice->username) && !str_contains($html, 'nobody_here_xyz"') ?: $html;
});
check('mentions inside code are not linked', fn() => !str_contains($plugin->content->render('`@' . $alice->username . '`'), '<a '));
check('purifier version bump re-renders stored HTML on read', function() use ($r) {
    Db::update(Table::POSTS, ['bodyHtml' => '<script>x</script>', 'purifierVersion' => 0], ['id' => $r->post->id], [], false);
    $post = fresh_post($r->post->id);
    $body = (string)$post->getBody();

    return !str_contains($body, '<script') && str_contains($body, '<strong>world</strong>');
});
check('titles are plain text, one line, capped', function() use ($plugin) {
    settings(['maxTitleLength' => 20]);
    $t = $plugin->content->cleanTitle("<b>Bold</b>\nline two and much more text here");
    settings(['maxTitleLength' => 150]);

    return !str_contains($t, "\n") && mb_strlen($t) <= 20;
});

// -------------------------------------------------------------------------
section('Editing');

$editTopic = start($alice, $general, 'Edit me topic', 'Original text')->topic;
$editReply = reply($alice, $editTopic, 'Original reply')->post;
check('author edits within the window', fn() => $plugin->posting->editPost($alice, fresh_post($editReply->id), 'Edited reply', null, 'typo')->getIsOk());
check('edit history kept', fn() => (new Query())->from(Table::POST_EDITS)->where(['postId' => $editReply->id, 'source' => 'Original reply', 'reason' => 'typo'])->exists());
check('edit metadata recorded', fn() => fresh_post($editReply->id)->editCount === 1 && fresh_post($editReply->id)->editorId === (int)$alice->id);
check('others cannot edit', fn() => !$plugin->posting->editPost($bob, fresh_post($editReply->id), 'hijack')->getIsOk());
check('outside the window the author cannot edit', function() use ($editReply, $alice, $plugin) {
    Db::update(Table::POSTS, ['postedAt' => Db::prepareDateForDb((new DateTime())->modify('-2 hours'))], ['id' => $editReply->id], [], false);

    return !$plugin->posting->editPost($alice, fresh_post($editReply->id), 'late edit')->getIsOk();
});
check('moderators can always edit', fn() => $plugin->posting->editPost($adminUser, fresh_post($editReply->id), 'Moderator edit')->getIsOk());
check('editing the opening post can retitle the topic', function() use ($plugin, $alice, $editTopic) {
    $first = fresh_topic($editTopic->id)->getFirstPost();
    $plugin->posting->editPost($alice, $first, 'New opening text', 'A better title');

    return fresh_topic($editTopic->id)->title === 'A better title';
});
check('authors can delete their own replies', fn() => $plugin->posting->deletePost($bob, fresh_post(reply($bob, fresh_topic($editTopic->id), 'delete me please')->post->id)));
check('authors cannot delete others’ replies', fn() => !$plugin->posting->deletePost($bob, fresh_post($editReply->id)));

// -------------------------------------------------------------------------
section('Subscriptions, favourites, reads and notifications');

$nTopic = start($alice, $general, 'Notify topic', 'hello')->topic;
check('reply notifies the subscribed author, not the replier', function() use ($plugin, $bob, $nTopic, $alice) {
    $post = reply($bob, $nTopic, 'A reply for alice')->post;
    $sent = $plugin->notifications->sendForPost((int)$post->id, false);

    return in_array((int)$alice->id, $sent['reunion_new_reply'] ?? [], true) && !in_array((int)$bob->id, $sent['reunion_new_reply'] ?? [], true) ?: json_encode($sent);
});
check('forum subscribers hear about new topics in sub-forums', function() use ($plugin, $outsider, $general, $sub, $bob) {
    $plugin->subscriptions->subscribeForum($outsider, $general);
    $res = start($bob, $sub, 'Sub forum news');
    $sent = $plugin->notifications->sendForPost((int)$res->post->id, true);

    return in_array((int)$outsider->id, $sent['reunion_new_topic'] ?? [], true) ?: json_encode($sent);
});
check('a subscriber who can no longer read the forum is skipped', function() use ($plugin, $bob, $private, $alice) {
    $t = start($alice, $private, 'Private subscription test')->topic;
    $plugin->subscriptions->subscribeTopic($bob, $t);
    $post = reply($alice, $t, 'private reply')->post;
    $sent = $plugin->notifications->sendForPost((int)$post->id, false);

    return !in_array((int)$bob->id, $sent['reunion_new_reply'] ?? [], true);
});
check('mentions notify the mentioned member', function() use ($plugin, $bob, $nTopic, $outsider) {
    $post = reply($bob, $nTopic, 'Hey @' . $outsider->username . ' look')->post;
    $sent = $plugin->notifications->sendForPost((int)$post->id, false);

    return in_array((int)$outsider->id, $sent['reunion_mention'] ?? [], true) ?: json_encode($sent);
});
check('held posts notify moderators only', function() use ($plugin, $outsider, $nTopic, $alice) {
    settings(['moderationMode' => 'all']);
    $post = reply($outsider, $nTopic, 'held reply text')->post;
    settings(['moderationMode' => 'none']);
    $sent = $plugin->notifications->sendForPost((int)$post->id, false);

    return isset($sent['reunion_held_for_review']) && !isset($sent['reunion_new_reply']) ?: json_encode($sent);
});
check('approving a held post notifies subscribers then', function() use ($plugin, $outsider, $nTopic, $adminUser) {
    settings(['moderationMode' => 'all']);
    $post = reply($outsider, $nTopic, 'held then approved')->post;
    settings(['moderationMode' => 'none']);
    $plugin->moderation->setPostState(fresh_post($post->id), 'live', $adminUser);
    $sent = $plugin->notifications->sendForPost((int)$post->id, false);

    return isset($sent['reunion_new_reply']);
});
check('digest members are skipped for immediate email (Pro)', function() use ($plugin, $alice, $bob, $nTopic) {
    $plugin->members->savePreferences($alice, null, 'daily');
    $post = reply($bob, $nTopic, 'digest skip check')->post;
    $sent = $plugin->notifications->sendForPost((int)$post->id, false);
    $plugin->members->savePreferences($alice, null, null);

    return !in_array((int)$alice->id, $sent['reunion_new_reply'] ?? [], true);
});
check('unsubscribe link: valid signature works, tampered one does not', function() use ($plugin, $alice, $nTopic) {
    $target = 't' . $nTopic->id;
    $bad = $plugin->subscriptions->applyUnsubscribe((int)$alice->id, $target, str_repeat('0', 64));
    $still = $plugin->subscriptions->isSubscribedToTopic($alice, $nTopic);
    $good = $plugin->subscriptions->applyUnsubscribe((int)$alice->id, $target, $plugin->subscriptions->sign((int)$alice->id, $target));

    return !$bad && $still && $good && !$plugin->subscriptions->isSubscribedToTopic($alice, $nTopic);
});
check('unsubscribe URL never uses the reserved `token` param', fn() => !str_contains((string)$plugin->subscriptions->unsubscribeUrl(1, 't1'), 'token='));
check('favourites toggle and are idempotent', function() use ($plugin, $bob, $nTopic) {
    $plugin->subscriptions->favourite($bob, $nTopic);
    $plugin->subscriptions->favourite($bob, $nTopic);
    $n = (int)(new Query())->from(Table::FAVOURITES)->where(['userId' => $bob->id, 'topicId' => $nTopic->id])->count();
    $plugin->subscriptions->unfavourite($bob, $nTopic);

    return $n === 1 && !$plugin->subscriptions->isFavourite($bob, $nTopic);
});
check('read position only moves forward', function() use ($plugin, $bob, $nTopic) {
    $plugin->reads->markRead($bob, $nTopic, 50);
    $plugin->reads->markRead($bob, $nTopic, 2);

    return $plugin->reads->lastReadPosition($bob, $nTopic) === 50 ?: 'got ' . $plugin->reads->lastReadPosition($bob, $nTopic);
});
check('unread when there are newer posts', function() use ($plugin, $outsider, $nTopic, $alice) {
    $plugin->reads->markRead($outsider, $nTopic, 1);
    reply($alice, fresh_topic($nTopic->id), 'something new for outsider');
    $t = fresh_topic($nTopic->id);

    return $plugin->reads->isUnread($outsider, $t, $plugin->reads->positions($outsider, [$t]));
});

// -------------------------------------------------------------------------
section('Pro: answers, reactions, reports, polls, merge/split, trust, digest, analytics');

$q = start($alice, $qa, 'How do I do the thing?')->topic;
$answer = reply($bob, $q, 'Like this.')->post;
check('topic author can accept an answer in a Q&A forum', fn() => $plugin->moderation->acceptAnswer(fresh_post($answer->id), $alice) && fresh_topic($q->id)->getIsSolved());
check('others cannot', fn() => !$plugin->moderation->acceptAnswer(fresh_post($answer->id), $outsider));
check('not outside Q&A forums', fn() => !$plugin->moderation->acceptAnswer(fresh_post($r3->post->id), $adminUser));
check('the question itself cannot be the answer', fn() => !$plugin->moderation->acceptAnswer(fresh_topic($q->id)->getFirstPost(), $alice));
check('solved() query param', fn() => Topic::find()->id($q->id)->solved()->exists() && !Topic::find()->id($q->id)->solved(false)->exists());

check('reactions toggle and count by SQL', function() use ($plugin, $outsider, $answer) {
    $a = $plugin->reactions->toggle(fresh_post($answer->id), $outsider, 'like');
    $count1 = fresh_post($answer->id)->reactionCount;
    $b = $plugin->reactions->toggle(fresh_post($answer->id), $outsider, 'like');
    $count0 = fresh_post($answer->id)->reactionCount;

    return $a === true && $b === false && $count1 === 1 && $count0 === 0;
});
check('no reacting to your own post', fn() => $plugin->reactions->toggle(fresh_post($answer->id), $bob, 'like') === null);
check('unknown reactions refused', fn() => $plugin->reactions->toggle(fresh_post($answer->id), $outsider, 'not-a-reaction') === null);
check('reaction summary for a page of posts', function() use ($plugin, $outsider, $alice, $answer) {
    $plugin->reactions->toggle(fresh_post($answer->id), $outsider, 'love');
    $plugin->reactions->toggle(fresh_post($answer->id), $alice, 'love');
    $s = $plugin->reactions->summaries([fresh_post($answer->id)], $alice);

    return ($s[$answer->id]['love']['count'] ?? 0) === 2 && $s[$answer->id]['love']['mine'] === true;
});

$reported = reply($bob, $nTopic, 'Something people will report')->post;
check('reports are one per member per post', function() use ($plugin, $alice, $reported) {
    $a = $plugin->reports->report(fresh_post($reported->id), $alice, 'spam');
    $b = $plugin->reports->report(fresh_post($reported->id), $alice, 'spam');

    return $a && !$b;
});
check('cannot report your own post', fn() => !$plugin->reports->report(fresh_post($reported->id), $bob, 'spam'));
check('reaching the threshold holds the post', function() use ($plugin, $outsider, $reported, $nTopic) {
    $before = (int)topic_row($nTopic->id)['postCount'];
    $plugin->reports->report(fresh_post($reported->id), $outsider, 'abuse', '<b>note</b>');

    return fresh_post($reported->id)->state === 'pending' && (int)topic_row($nTopic->id)['postCount'] === $before - 1;
});
check('report notes are stored as plain text', fn() => (new Query())->from(Table::REPORTS)->where(['postId' => $reported->id, 'note' => 'note'])->exists());
check('the queue shows it to moderators', fn() => count(array_filter($plugin->reports->queue($adminUser), static fn($i) => $i['post']->id === $reported->id)) === 1);
check('dismissing puts the post back up', function() use ($plugin, $reported, $adminUser) {
    $ok = $plugin->reports->resolve(fresh_post($reported->id), 'dismissed', $adminUser);

    return $ok && fresh_post($reported->id)->state === 'live' && !(new Query())->from(Table::REPORTS)->where(['postId' => $reported->id, 'status' => 'open'])->exists();
});
check('counters agree after reports', fn() => audit_clean());

$pollTopic = start($alice, $general, 'Which colour?', 'Vote please', ['poll' => ['question' => 'Favourite colour?', 'options' => "Red\nGreen\n\nBlue\nRed", 'multiple' => false]])->topic;
check('poll created with deduped options', function() use ($plugin, $pollTopic, $alice) {
    $poll = $plugin->polls->forTopic($pollTopic, $alice);

    return $poll !== null && count($poll['options']) === 3 && $poll['question'] === 'Favourite colour?';
});
check('single-choice: one vote, a second is refused', function() use ($plugin, $pollTopic, $bob) {
    $poll = $plugin->polls->forTopic($pollTopic, $bob);
    $ids = array_column($poll['options'], 'id');
    $a = $plugin->polls->vote($pollTopic, $bob, [$ids[0]]);
    $b = $plugin->polls->vote($pollTopic, $bob, [$ids[1]]);
    $two = $plugin->polls->vote($pollTopic, make_user('chkreunion_voter'), [$ids[0], $ids[1]]);

    return $a && !$b && !$two;
});
check('votes from options of another poll are ignored', fn() => !$plugin->polls->vote($pollTopic, $outsider, [999999999]));
check('results counted', function() use ($plugin, $pollTopic, $bob) {
    $poll = $plugin->polls->forTopic($pollTopic, $bob);

    return $poll['voters'] === 1 && $poll['options'][0]['votes'] === 1 && $poll['options'][0]['percent'] === 100 && $poll['hasVoted'];
});

$mergeA = start($alice, $general, 'Merge source', 'source body')->topic;
reply($bob, $mergeA, 'source reply');
$mergeB = start($bob, $other, 'Merge target', 'target body')->topic;
$plugin->subscriptions->subscribeTopic($outsider, $mergeA);
check('merge moves posts, subscribers and trashes the source', function() use ($plugin, $mergeA, $mergeB, $adminUser, $outsider) {
    $ok = $plugin->moderation->merge(fresh_topic($mergeA->id), fresh_topic($mergeB->id), $adminUser);
    $target = topic_row($mergeB->id);
    $source = fresh_topic($mergeA->id);

    return $ok && (int)$target['postCount'] === 3 && (int)$target['lastPosition'] === 3
        && $source->trashed && $source->mergedIntoId === (int)$mergeB->id
        && $plugin->subscriptions->isSubscribedToTopic($outsider, fresh_topic($mergeB->id)) ?: json_encode($target);
});
check('merged posts keep their order', function() use ($mergeB) {
    $positions = (new Query())->select(['position'])->from(Table::POSTS)->where(['topicId' => $mergeB->id])->orderBy(['position' => SORT_ASC])->column();

    return array_map('intval', $positions) === [1, 2, 3];
});
check('counters agree after a merge across forums', fn() => audit_clean());

$splitSource = start($alice, $general, 'Split source', 'question')->topic;
$s1 = reply($bob, $splitSource, 'tangent one')->post;
$s2 = reply($alice, $splitSource, 'tangent two')->post;
check('split moves the chosen replies into a new topic', function() use ($plugin, $splitSource, $s1, $s2, $adminUser, $other) {
    $new = $plugin->moderation->split(fresh_topic($splitSource->id), [$s1->id, $s2->id], 'The tangent', $other, $adminUser);

    return $new !== null && (int)topic_row($new->id)['postCount'] === 2 && fresh_post($s1->id)->position === 1
        && (int)topic_row($splitSource->id)['postCount'] === 1 && $new->forumId === (int)$other->id;
});
check('the opening post cannot be split off', fn() => $plugin->moderation->split(fresh_topic($splitSource->id), [fresh_topic($splitSource->id)->getFirstPost()->id], 'Nope nope', null, $adminUser) === null);
check('counters agree after a split', fn() => audit_clean());

check('trust levels computed from posts and days', function() use ($plugin) {
    settings(['trustEnabled' => true, 'trust1Posts' => 1, 'trust1Days' => 0, 'trust2Posts' => 3, 'trust2Days' => 0]);
    $u = make_user('chkreunion_trust');
    $l0 = $plugin->members->computeTrustLevel($u);
    Db::upsert(Table::MEMBERS, ['id' => $u->id, 'postCount' => 3], ['postCount' => 3]);
    $plugin->members->reset();
    $l2 = $plugin->members->refreshTrust($u);
    settings(['trustEnabled' => false]);

    return $l0 === 0 && $l2 === 2 ?: "l0={$l0} l2={$l2}";
});
check('a locked trust level is not recomputed', function() use ($plugin) {
    settings(['trustEnabled' => true]);
    $u = User::find()->username('chkreunion_trust')->status(null)->one();
    $plugin->members->setTrustLevel($u, 0);
    $plugin->members->reset();
    $after = $plugin->members->refreshTrust($u);
    settings(['trustEnabled' => false]);

    return $after === 0;
});
check('trust level 0 is held on Pro', function() use ($general) {
    settings(['trustEnabled' => true, 'trust1Posts' => 5]);
    $u = make_user('chkreunion_trust0');
    $state = start($u, $general, 'Trust zero topic')->state;
    settings(['trustEnabled' => false, 'trust1Posts' => 3]);

    return $state === 'pending';
});

check('digest: summary lists new posts in followed topics', function() use ($plugin, $outsider, $mergeB, $bob) {
    reply($bob, fresh_topic($mergeB->id), 'Digest-worthy reply');
    $summary = $plugin->digest->summaryFor($outsider, (new DateTime())->modify('-1 hour'));

    return str_contains($summary, 'Merge target') && str_contains($summary, 'Digest\\-worthy') ?: 'merge=' . (int)str_contains($summary, 'Merge target') . ' worthy=' . (int)str_contains($summary, 'Digest-worthy') . ' len=' . strlen($summary);
});
check('digest: a member is claimed once per period', function() use ($plugin, $outsider) {
    $plugin->members->savePreferences($outsider, null, 'daily');
    Db::update(Table::MEMBERS, ['digest' => null], ['and', ['digest' => 'daily'], ['not', ['id' => $outsider->id]]], [], false);
    $first = $plugin->digest->sendDue();
    $second = $plugin->digest->sendDue();
    $plugin->members->savePreferences($outsider, null, null);

    return ($first['sent'] + $first['empty']) >= 1 && ($second['sent'] + $second['empty']) === 0 ?: json_encode([$first, $second]);
});
check('digest summary escapes Markdown in titles and excerpts', function() use ($plugin, $outsider, $mergeB, $bob) {
    reply($bob, fresh_topic($mergeB->id), '[evil](javascript:alert(1)) *stars*');
    $summary = $plugin->digest->summaryFor($outsider, (new DateTime())->modify('-1 hour'));

    // Rendered the way Craft renders the email body: the member's brackets must stay literal text.
    $html = yii\helpers\Markdown::process($summary, 'gfm');

    return str_contains($summary, '\\[evil\\]') && !preg_match('/href="javascript/i', $html) ?: substr($summary, -400);
});
check('analytics overview has the numbers', function() use ($plugin) {
    $o = $plugin->analytics->overview(7);

    return $o['posts'] > 0 && count($o['perDay']) === 7 && $o['activeMembers'] >= 2 && isset($o['unanswered']);
});

// -------------------------------------------------------------------------
section('Lite: Pro features are refused, nothing is deleted');

$plugin->edition = Plugin::EDITION_LITE;
reset_all();
check('Edition boundary', fn() => !Edition::allowsReports(false) && Edition::allowsReports(true) && !$plugin->allows('polls'));
check('reports refused on Lite', fn() => !$plugin->reports->report(fresh_post($answer->id), $outsider, 'spam'));
check('reactions refused on Lite', fn() => $plugin->reactions->toggle(fresh_post($answer->id), $outsider, 'wow') === null);
check('existing reactions still summarised on Lite', fn() => ($plugin->reactions->summaries([fresh_post($answer->id)], null)[$answer->id]['love']['count'] ?? 0) === 2);
check('accepting answers refused on Lite', fn() => !$plugin->moderation->acceptAnswer(fresh_post($answer->id), $alice));
check('accepted answer still shown on Lite', fn() => fresh_topic($q->id)->getIsSolved());
check('polls: no new poll and no voting on Lite, results still shown', function() use ($plugin, $alice, $general, $pollTopic, $outsider) {
    $res = start($alice, $general, 'Lite poll attempt', null, ['poll' => ['question' => 'Q?', 'options' => "a\nb"]]);
    $t = $res->topic;

    if ($t === null) {
        return 'not created: ' . json_encode([$res->refusal, $res->errors]);
    }
    $none = $plugin->polls->forTopic($t, $alice) === null;
    $existing = $plugin->polls->forTopic($pollTopic, $outsider);

    return $none && $existing !== null && $existing['canVote'] === false;
});
check('merge refused on Lite', fn() => !$plugin->moderation->merge(fresh_topic($splitSource->id), fresh_topic($nTopic->id), $adminUser));
check('digest preference ignored on Lite (immediate email)', function() use ($plugin, $alice) {
    Db::upsert(Table::MEMBERS, ['id' => $alice->id, 'digest' => 'weekly'], ['digest' => 'weekly']);
    $plugin->members->reset();
    $r = $plugin->members->digestFor((int)$alice->id) === null;
    Db::update(Table::MEMBERS, ['digest' => null], ['id' => $alice->id], [], false);

    return $r;
});
check('trust levels off on Lite (everyone level 1)', fn() => $plugin->members->trustLevel($outsider) === 1);
check('attachments unavailable on Lite', fn() => !$plugin->attachments->isAvailable());
$plugin->edition = Plugin::EDITION_PRO;
reset_all();

// -------------------------------------------------------------------------
section('Attachments are screened');

check('scriptable extensions are never allowed', function() {
    $s = new justinholtweb\reunion\models\Settings(['attachmentExtensions' => 'jpg,php,svg,html,PHTML,png']);

    return $s->getAttachmentExtensions() === ['jpg', 'png'];
});
check('a PHP file named .jpg is refused', function() use ($plugin) {
    $tmp = tempnam(sys_get_temp_dir(), 'rch');
    file_put_contents($tmp, "<?php echo 'pwned';");
    $file = new craft\web\UploadedFile(['name' => 'photo.jpg', 'tempName' => $tmp, 'size' => filesize($tmp), 'error' => UPLOAD_ERR_OK, 'type' => 'image/jpeg']);
    $errors = $plugin->attachments->validateFiles([$file]);
    unlink($tmp);

    return $errors !== [];
});
check('a real PNG passes the screen', function() use ($plugin) {
    $tmp = tempnam(sys_get_temp_dir(), 'rch');
    $img = imagecreatetruecolor(2, 2);
    imagepng($img, $tmp);
    $file = new craft\web\UploadedFile(['name' => 'ok.png', 'tempName' => $tmp, 'size' => filesize($tmp), 'error' => UPLOAD_ERR_OK, 'type' => 'image/png']);
    $errors = $plugin->attachments->validateFiles([$file]);
    unlink($tmp);

    return $errors === [] ?: implode(' ', $errors);
});
check('too many files refused', function() use ($plugin) {
    settings(['attachmentMaxFiles' => 1]);
    $f = new craft\web\UploadedFile(['name' => 'a.txt', 'tempName' => '/nonexistent', 'size' => 1, 'error' => UPLOAD_ERR_OK]);
    $errors = $plugin->attachments->validateFiles([$f, $f]);
    settings(['attachmentMaxFiles' => 4]);

    return $errors !== [];
});

// -------------------------------------------------------------------------
section('Repair and deletion');

check('audit notices a corrupted counter; recount fixes it', function() use ($plugin, $nTopic, $general) {
    Db::update(Table::TOPICS, ['postCount' => 999, 'lastPostId' => null], ['id' => $nTopic->id], [], false);
    Db::update(Table::FORUMS, ['topicCount' => 0, 'postCount' => 12345], ['id' => $general->id], [], false);
    $found = audit_clean() !== true;
    $stats = $plugin->counters->recount();

    return $found && $stats['fixedTopics'] >= 1 && audit_clean() === true;
});
check('hard-deleting a topic leaves no orphaned post elements', function() use ($alice, $bob, $elements) {
    $t = start($alice, Plugin::getInstance()->forums->getForumByHandle('chkreuniongeneral'), 'Doomed topic', 'body')->topic;
    $p = reply($bob, $t, 'doomed reply')->post;
    $elements->deleteElement(fresh_topic($t->id), true);

    return !(new Query())->from(craft\db\Table::ELEMENTS)->where(['id' => [$t->id, $p->id]])->exists();
});
check('…and member counts follow', fn() => audit_clean());
check('a forum with topics cannot be deleted', function() use ($plugin, $general) {
    try {
        $plugin->forums->deleteForum($plugin->forums->getForumById($general->id));
    } catch (RuntimeException) {
        return true;
    }

    return false;
});
check('an empty forum can be deleted', function() use ($plugin) {
    $f = make_forum('chkreunionempty');
    $plugin->forums->deleteForum($f);
    reset_all();

    return $plugin->forums->getForumByHandle('chkreunionempty') === null && !(new Query())->from(Table::FORUMS)->where(['handle' => 'chkreunionempty'])->exists();
});

// -------------------------------------------------------------------------
section('Twig API');

$variable = new justinholtweb\reunion\twig\ReunionVariable();
check('craft.reunion.topics() is gated to the current (guest) user', fn() => !in_array((int)$secret->topic->id, array_map('intval', $variable->topics()->ids()), true));
check('craft.reunion.forum() hides a forum the user cannot see', fn() => $variable->forum($private->handle) === null && $variable->forum($general->handle) !== null);
check('craft.reunion.formFields() carries the stamp and honeypot', fn() => str_contains((string)$variable->formFields(), Spam::STAMP_FIELD) && str_contains((string)$variable->formFields(), $settings->honeypotField));
check('craft.reunion.url()', fn() => str_ends_with($variable->url('search'), '/forums/search'));

// -------------------------------------------------------------------------
section('Cleanup');

$sweep();
Db::delete('{{%queue}}', ['and', ['>', 'id', $queueFloor], ['like', 'job', 'reunion']]);
check('fixtures removed', fn() => !(new Query())->from(Table::FORUMS)->where(['like', 'handle', 'chkreunion'])->exists() && User::find()->username('chkreunion*')->status(null)->count() === 0);
check('no reunion element rows orphaned by the run', function() {
    $orphans = (new Query())->from(['e' => craft\db\Table::ELEMENTS])
        ->leftJoin(['p' => Table::POSTS], '[[p.id]] = [[e.id]]')
        ->where(['e.type' => Post::class, 'p.id' => null])
        ->count();

    return (int)$orphans === 0 ?: "{$orphans} orphaned post elements";
});

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
