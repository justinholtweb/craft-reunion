<?php
/**
 * Counters under real concurrency.
 *
 *     docker exec -w /var/www/html ddev-plugin-testing-web php /var/www/craft-reunion/tests/integration/concurrency.php
 *
 * The orchestrator never boots Craft (a forked child would inherit its MySQL socket). It runs a
 * setup process, then N worker processes **at the same time** — each posting replies to the same
 * topic, trashing and restoring some of its own, and one more that trashes and restores the
 * whole topic while they work — and then a verify process that compares every counter and
 * pointer with what the posts say, checks positions are unique, and cleans up.
 */

$self = __FILE__;
$mode = $argv[1] ?? 'orchestrate';

if ($mode === 'orchestrate') {
    $workers = 8;
    $perWorker = 12;

    $run = static function(array $args) use ($self): array {
        $cmd = array_merge([PHP_BINARY, $self], $args);
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, '/var/www/html');
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        $code = proc_close($proc);

        return [$code, $out, $err];
    };

    [$code, $out, $err] = $run(['setup']);
    $fixture = json_decode(trim((string)$out), true);

    if ($code !== 0 || !is_array($fixture)) {
        echo "setup failed ($code): $out $err\n";
        exit(1);
    }

    echo "Concurrency: {$workers} workers × {$perWorker} replies into topic {$fixture['topicId']}, plus a topic trasher\n";

    $procs = [];
    $start = microtime(true);

    for ($i = 0; $i < $workers; $i++) {
        $userId = $fixture['userIds'][$i % count($fixture['userIds'])];
        $procs[] = proc_open([PHP_BINARY, $self, 'work', (string)$fixture['topicId'], (string)$userId, (string)$perWorker, (string)$i], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i], '/var/www/html');
    }

    $procs[] = proc_open([PHP_BINARY, $self, 'trasher', (string)$fixture['topicId']], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes['t'], '/var/www/html');

    $failures = 0;
    $made = 0;

    foreach ($procs as $k => $proc) {
        $key = $k < $workers ? $k : 't';
        $out = stream_get_contents($pipes[$key][1]);
        $err = stream_get_contents($pipes[$key][2]);
        $code = proc_close($proc);

        if ($code !== 0) {
            $failures++;
            echo "  worker {$key} exited {$code}: " . trim($out . ' ' . $err) . "\n";
        } elseif ($key !== 't') {
            $made += (int)trim($out);
        }
    }

    printf("  workers finished in %.1fs, %d replies saved\n", microtime(true) - $start, $made);

    [$code, $out, $err] = $run(['verify', (string)$fixture['topicId'], (string)$fixture['forumId'], (string)$made, json_encode($fixture['userIds'])]);
    echo $out;

    if ($err !== '') {
        echo $err;
    }

    exit($failures > 0 || $code !== 0 ? 1 : 0);
}

// Everything below runs in a child process with Craft booted.
// -------------------------------------------------------------------------

require '/var/www/html/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use justinholtweb\reunion\elements\Post;
use justinholtweb\reunion\elements\Topic;
use justinholtweb\reunion\models\Forum;
use justinholtweb\reunion\Plugin;
use justinholtweb\reunion\records\Table;

$plugin = Plugin::getInstance();
$settings = $plugin->getSettings();

foreach ([
    'minSecondsBetweenPosts' => 0, 'maxTopicsPerHour' => 0, 'maxPostsPerHour' => 0, 'minSubmitSeconds' => 0,
    'moderationMode' => 'none', 'trustEnabled' => false, 'notificationsEnabled' => false, 'akismetKey' => '',
    'blockedWords' => '', 'newMemberLinkLimit' => 50,
] as $k => $v) {
    $settings->$k = $v;
}

if ($mode === 'setup') {
    // Sweep an earlier crashed run.
    foreach ((new Query())->select(['id'])->from(Table::FORUMS)->where(['like', 'handle', 'concreunion%', false])->column() as $id) {
        foreach (Topic::find()->forumId($id)->status(null)->trashed(null)->all() as $t) {
            Craft::$app->getElements()->deleteElement($t, true);
        }
        Db::delete(Table::FORUMS, ['id' => $id]);
    }

    foreach (User::find()->username('concreunion*')->status(null)->all() as $u) {
        Craft::$app->getElements()->deleteElement($u, true);
    }

    $plugin->forums->reset();
    $parent = new Forum(['name' => 'Conc parent', 'handle' => 'concreunionparent', 'slug' => 'concreunionparent', 'type' => Forum::TYPE_CATEGORY]);
    $plugin->forums->saveForum($parent);
    $forum = new Forum(['name' => 'Conc', 'handle' => 'concreunionforum', 'slug' => 'concreunionforum', 'parentId' => $parent->id, 'parentUid' => $parent->uid]);
    $plugin->forums->saveForum($forum);
    $plugin->forums->reset();

    $userIds = [];

    for ($i = 0; $i < 4; $i++) {
        $u = new User(['username' => 'concreunion' . $i, 'email' => "concreunion{$i}@example.test"]);
        Craft::$app->getElements()->saveElement($u);
        Craft::$app->getUsers()->activateUser($u);
        $userIds[] = (int)$u->id;
    }

    $owner = User::find()->id($userIds[0])->status(null)->one();
    $result = $plugin->posting->startTopic($owner, $plugin->forums->getForumById((int)$forum->id), 'Concurrency topic', 'Opening');

    echo json_encode(['topicId' => $result->topic?->id, 'forumId' => (int)$forum->id, 'parentId' => (int)$parent->id, 'userIds' => $userIds]);
    exit($result->topic ? 0 : 1);
}

/**
 * Retry a Craft-level deadlock. Craft's own restoreElements() deletes and re-inserts searchindex
 * rows inside its transaction, and two restores at once can deadlock on that table's gap locks —
 * nothing of Reunion's is in that cycle. The transaction was rolled back whole, counters included,
 * so retrying is what a moderator clicking again would do.
 */
function retrying(callable $fn): mixed
{
    for ($i = 0; ; $i++) {
        try {
            return $fn();
        } catch (yii\db\Exception $e) {
            if ($i >= 5 || !str_contains($e->getMessage(), 'Deadlock')) {
                throw $e;
            }

            usleep(random_int(10000, 60000));
        }
    }
}

if ($mode === 'work') {
    [, , $topicId, $userId, $count, $worker] = $argv;
    $user = User::find()->id((int)$userId)->status(null)->one();
    $made = 0;
    $mine = [];

    for ($i = 0; $i < (int)$count; $i++) {
        $topic = Topic::find()->id((int)$topicId)->status(null)->trashed(null)->one();

        if ($topic->trashed) {
            // The trasher has it; posting into a trashed topic is refused, which is correct.
            // Restore our own view by waiting a moment rather than counting a refusal as a post.
            usleep(30000);
            $i--;
            continue;
        }

        $result = $plugin->posting->reply($user, $topic, "worker {$worker} reply {$i} " . uniqid('', true));

        if ($result->post !== null) {
            $made++;
            $mine[] = (int)$result->post->id;
        }

        // Every third reply: trash it, and restore every other one of those.
        if ($result->post !== null && $i % 3 === 2) {
            $postId = (int)$result->post->id;
            retrying(fn() => Craft::$app->getElements()->deleteElement(Post::find()->id($postId)->status(null)->one()));

            if ($i % 2 === 0) {
                retrying(fn() => Craft::$app->getElements()->restoreElement(Post::find()->id($postId)->status(null)->trashed(true)->one()));
            }
        }
    }

    echo $made;
    exit(0);
}

if ($mode === 'trasher') {
    [, , $topicId] = $argv;

    for ($i = 0; $i < 6; $i++) {
        usleep(random_int(50000, 200000));
        $topic = Topic::find()->id((int)$topicId)->status(null)->one();

        if ($topic !== null) {
            retrying(fn() => Craft::$app->getElements()->deleteElement($topic));
            usleep(random_int(20000, 80000));
            retrying(function() use ($topicId) {
                $trashed = Topic::find()->id((int)$topicId)->status(null)->trashed(true)->one();

                return $trashed !== null ? Craft::$app->getElements()->restoreElement($trashed) : true;
            });
        }
    }

    exit(0);
}

if ($mode === 'verify') {
    [, , $topicId, $forumId, $made, $userIdsJson] = $argv;
    $topicId = (int)$topicId;
    $forumId = (int)$forumId;
    $userIds = json_decode($userIdsJson, true);
    $passed = 0;
    $failed = 0;

    $check = static function(string $label, callable $test) use (&$passed, &$failed) {
        try {
            $r = $test();
        } catch (Throwable $e) {
            $r = get_class($e) . ': ' . $e->getMessage();
        }

        if ($r === true) {
            $passed++;
            echo "  ✓ {$label}\n";
        } else {
            $failed++;
            echo "  ✗ {$label}\n    " . (is_string($r) ? $r : var_export($r, true)) . "\n";
        }
    };

    $topic = (new Query())->from(Table::TOPICS)->where(['id' => $topicId])->one();
    $live = (int)(new Query())->from(Table::POSTS)->where(['topicId' => $topicId, 'state' => 'live', 'isTrashed' => false])->count();
    $all = (int)(new Query())->from(Table::POSTS)->where(['topicId' => $topicId])->count();
    $positions = array_map('intval', (new Query())->select(['position'])->from(Table::POSTS)->where(['topicId' => $topicId])->column());
    $plugin->forums->reset();
    $forum = (new Query())->from(Table::FORUMS)->where(['id' => $forumId])->one();
    $parentId = $plugin->forums->getForumById($forumId)?->parentId;
    $parent = (new Query())->from(Table::FORUMS)->where(['id' => $parentId])->one();

    $check('every reply was saved', fn() => $all === (int)$made + 1 ?: "rows {$all}, workers said " . ((int)$made + 1));
    $check('topic ended up live and untrashed', fn() => !(bool)$topic['isTrashed'] && $topic['state'] === 'live');
    $check('topic postCount equals the live posts', fn() => (int)$topic['postCount'] === $live ?: "postCount {$topic['postCount']}, live {$live}");
    $check('positions are unique', fn() => count($positions) === count(array_unique($positions)) ?: 'duplicates: ' . json_encode(array_diff_assoc($positions, array_unique($positions))));
    $check('positions are contiguous 1..n', function() use ($positions) {
        sort($positions);

        return $positions === range(1, count($positions)) ?: 'gaps';
    });
    $check('lastPosition equals the highest position', fn() => (int)$topic['lastPosition'] === max($positions));
    $check('topic pointer is the newest live post', function() use ($topic, $topicId) {
        $newest = (int)(new Query())->select(['id'])->from(Table::POSTS)->where(['topicId' => $topicId, 'state' => 'live', 'isTrashed' => false])
            ->orderBy(['postedAt' => SORT_DESC, 'id' => SORT_DESC])->limit(1)->scalar();

        return (int)$topic['lastPostId'] === $newest ?: "pointer {$topic['lastPostId']}, newest {$newest}";
    });
    $check('forum counts equal the topic', fn() => (int)$forum['topicCount'] === 1 && (int)$forum['postCount'] === $live ?: "forum {$forum['topicCount']}/{$forum['postCount']}, live {$live}");
    $check('parent category rolls up the same', fn() => (int)$parent['topicCount'] === 1 && (int)$parent['postCount'] === $live ?: "parent {$parent['topicCount']}/{$parent['postCount']}");
    $check('forum pointers name the newest post', fn() => (int)$forum['lastPostId'] === (int)$topic['lastPostId'] && (int)$parent['lastPostId'] === (int)$topic['lastPostId']);
    $check('member post counts equal their live posts', function() use ($userIds) {
        foreach ($userIds as $id) {
            $stored = (int)(new Query())->select(['postCount'])->from(Table::MEMBERS)->where(['id' => $id])->scalar();
            $actual = (int)(new Query())->from(Table::POSTS)->where(['authorId' => $id, 'state' => 'live', 'isTrashed' => false])->count();

            if ($stored !== $actual) {
                return "user {$id}: {$stored} vs {$actual}";
            }
        }

        return true;
    });
    $check('the audit finds nothing for these rows', function() use ($plugin, $topicId) {
        $problems = array_filter($plugin->counters->audit(), static fn($p) => str_contains($p, (string)$topicId) || str_contains($p, 'concreunion'));

        return $problems === [] ?: implode('; ', $problems);
    });

    // Clean up.
    foreach (Topic::find()->forumId($forumId)->status(null)->trashed(null)->all() as $t) {
        Craft::$app->getElements()->deleteElement($t, true);
    }

    Db::delete(Table::FORUMS, ['id' => $forumId]);
    Db::delete(Table::FORUMS, ['id' => $parentId]);

    foreach (User::find()->id($userIds)->status(null)->all() as $u) {
        Craft::$app->getElements()->deleteElement($u, true);
    }

    echo "\n{$passed} passed, {$failed} failed\n";
    exit($failed > 0 ? 1 : 0);
}
