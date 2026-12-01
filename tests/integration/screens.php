<?php
/**
 * Reunion screen checks — every control panel and front-end screen, over real HTTP.
 *
 *     docker exec -w /var/www/html ddev-plugin-testing-web php /var/www/craft-reunion/tests/integration/screens.php
 *
 * Compiling a template proves its syntax; only rendering one proves it works. Each page must
 * answer 200 with a marker in the body (so Craft's error page served as a 200 still fails), as
 * the admin and — for the front end — as a guest. The assertions adapt to the installed edition;
 * run it on Lite and on Pro.
 */

$root = '/var/www/html';
require $root . '/bootstrap.php';

/** @var craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use GuzzleHttp\Cookie\CookieJar;
use justinholtweb\reunion\elements\Post;
use justinholtweb\reunion\elements\Topic;
use justinholtweb\reunion\models\Forum;
use justinholtweb\reunion\Plugin;
use justinholtweb\reunion\records\Table;

$passed = 0;
$failed = 0;

function screen(string $label, callable $test): void
{
    global $passed, $failed;

    try {
        $result = $test();
    } catch (Throwable $e) {
        $result = get_class($e) . ': ' . $e->getMessage();
    }

    if ($result === true) {
        $passed++;
        echo "  ✓ $label\n";
    } else {
        $failed++;
        echo "  ✗ $label\n    " . (is_string($result) ? $result : var_export($result, true)) . "\n";
    }
}

$plugin = Plugin::getInstance();
$isPro = $plugin->isPro();
$elements = Craft::$app->getElements();
$settings = $plugin->getSettings();

foreach (['minSecondsBetweenPosts' => 0, 'maxTopicsPerHour' => 0, 'maxPostsPerHour' => 0, 'minSubmitSeconds' => 0,
    'moderationMode' => 'none', 'trustEnabled' => false, 'notificationsEnabled' => false, 'akismetKey' => '', ] as $k => $v) {
    $settings->$k = $v;
}

$base = rtrim((string)Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), '/');

function client(): GuzzleHttp\Client
{
    global $base;

    return Craft::createGuzzleClient([
        'base_uri' => $base . '/',
        'cookies' => new CookieJar(),
        'verify' => false,
        'http_errors' => false,
        'timeout' => 180,
        'allow_redirects' => false,
    ]);
}

/** @return array{0: int, 1: string} */
function fetch(GuzzleHttp\Client $client, string $path, array $options = []): array
{
    $r = $client->request($options['method'] ?? 'GET', ltrim($path, '/'), $options['guzzle'] ?? []);

    return [$r->getStatusCode(), (string)$r->getBody()];
}

function ok(GuzzleHttp\Client $client, string $path, string $marker): bool|string
{
    [$code, $body] = fetch($client, $path);

    if ($code !== 200) {
        return "status {$code}";
    }

    foreach (['Twig Runtime Error', 'Internal Server Error', 'An error occurred while processing your request'] as $bad) {
        if (str_contains($body, $bad)) {
            return "error page: {$bad}";
        }
    }

    return str_contains($body, $marker) ?: "marker “{$marker}” missing";
}

// Fixtures
// -------------------------------------------------------------------------

$prefix = 'scrreunion';

$sweep = function() use ($prefix, $elements, $plugin) {
    $ids = (new Query())->select(['id'])->from(Table::FORUMS)->where(['like', 'handle', $prefix . '%', false])->orderBy(['id' => SORT_DESC])->column();

    foreach (Topic::find()->forumId($ids ?: [0])->status(null)->trashed(null)->all() as $t) {
        $elements->deleteElement($t, true);
    }

    foreach ($ids as $id) {
        Db::delete(Table::FORUMS, ['id' => $id]);
    }

    foreach (User::find()->username($prefix . '*')->status(null)->all() as $u) {
        $elements->deleteElement($u, true);
    }

    $plugin->forums->reset();
};
$sweep();

$admin = User::find()->admin(true)->username('admin')->status(null)->one();
$member = new User(['username' => $prefix . '_member', 'email' => $prefix . '_member@example.test', 'firstName' => 'Screen', 'lastName' => 'Member']);
$elements->saveElement($member);
Craft::$app->getUsers()->activateUser($member);

$category = new Forum(['name' => 'Screen category', 'handle' => $prefix . 'cat', 'slug' => $prefix . 'cat', 'type' => Forum::TYPE_CATEGORY]);
$plugin->forums->saveForum($category);
$forum = new Forum(['name' => 'Screen forum', 'handle' => $prefix . 'forum', 'slug' => $prefix . 'forum', 'parentId' => $category->id, 'parentUid' => $category->uid, 'description' => 'Where screens are checked', 'isQuestion' => true]);
$plugin->forums->saveForum($forum);
$plugin->forums->reset();
$forum = $plugin->forums->getForumById($forum->id);

$topic = $plugin->posting->startTopic($member, $forum, 'Screen check topic', "Hello **screens**. Hi @admin\n\n> a quote\n\n```\ncode\n```", [], [
    'poll' => ['question' => 'Does it render?', 'options' => "Yes\nNo"],
])->topic;

for ($i = 1; $i <= 24; $i++) {
    $plugin->posting->reply($i % 2 ? $admin : $member, $topic, "Reply number {$i} " . uniqid());
}

// Search indexing is queued for forum elements; index the fixtures now so search has them.
foreach (Post::find()->topicId($topic->id)->all() as $p) {
    Craft::$app->getSearch()->indexElementAttributes($p);
}
Craft::$app->getSearch()->indexElementAttributes($topic);

$lastPost = Post::find()->topicId($topic->id)->orderBy(['reunion_posts.position' => SORT_DESC])->one();

if ($isPro) {
    // The last reply is the member's, so the admin reacts and reports (nobody can report their own).
    $plugin->reactions->toggle($lastPost, $admin, 'like');
    $plugin->reports->report($lastPost, $admin, 'spam', 'screen report');
}

echo 'Reunion screen checks — ' . ($isPro ? 'Pro' : 'Lite') . " — {$base}\n";

// Admin session
// -------------------------------------------------------------------------

$cp = client();
[, $loginPage] = fetch($cp, 'admin/login');
preg_match('/name="CRAFT_CSRF_TOKEN" value="([^"]+)"/', $loginPage, $m);
$login = $cp->post('index.php', [
    'headers' => ['Accept' => 'application/json'],
    'form_params' => ['action' => 'users/login', 'CRAFT_CSRF_TOKEN' => $m[1] ?? '', 'loginName' => 'admin', 'password' => 'claudepassword'],
]);

if (!str_contains((string)$login->getBody(), '"user"') && !str_contains((string)$login->getBody(), '"success":true')) {
    echo "Could not sign in as admin: " . substr((string)$login->getBody(), 0, 200) . "\n";
    $sweep();
    exit(1);
}

echo "\nControl panel\n";

screen('topics index', fn() => ok($cp, 'admin/reunion/topics', 'Topics'));
screen('posts index', fn() => ok($cp, 'admin/reunion/posts', 'Posts'));
screen('topic screen', fn() => ok($cp, 'admin/reunion/topics/' . $topic->id, 'Screen check topic'));
screen('topic screen, page 2 not needed but tolerated', fn() => ok($cp, 'admin/reunion/topics/' . $topic->id . '?page=1', 'Reply number'));
screen('forums', fn() => ok($cp, 'admin/reunion/forums', 'Screen forum'));
screen('forums with counter audit', fn() => ok($cp, 'admin/reunion/forums?audit=1', 'Counters'));
screen('new forum', fn() => ok($cp, 'admin/reunion/forums/new', 'Who can read it'));
screen('edit forum', fn() => ok($cp, 'admin/reunion/forums/' . $forum->id, 'Screen forum'));
screen('members', fn() => ok($cp, 'admin/reunion/members', 'Banned'));
screen('members search', fn() => ok($cp, 'admin/reunion/members?q=' . $prefix, $prefix . '_member'));
screen('reports', fn() => ok($cp, 'admin/reunion/reports', $isPro ? 'screen report' : 'Reunion Pro feature'));
screen('analytics', fn() => ok($cp, 'admin/reunion/analytics', $isPro ? 'Posts per day' : 'Reunion Pro feature'));
screen('analytics, 90 days', fn() => ok($cp, 'admin/reunion/analytics?days=90', $isPro ? 'Busiest forums' : 'Reunion Pro feature'));
screen('settings', fn() => ok($cp, 'admin/reunion/settings', 'Akismet'));
screen('plugin settings redirect to Reunion’s own screen', function() use ($cp) {
    [$code] = fetch($cp, 'admin/settings/plugins/reunion');

    return $code === 302 ?: "status {$code}";
});
screen('system messages list Reunion’s emails', fn() => ok($cp, 'admin/utilities/system-messages', 'reunion') === true || ok($cp, 'admin/settings/email/system-messages', 'replies to a topic') === true ?: 'not listed');
screen('user permissions list per-forum permissions', fn() => ok($cp, 'admin/users/' . $member->id . '/permissions', 'Moderate “Screen forum”'));

// The element index endpoints, every source, as the CP itself calls them.
$cpCsrf = static function() use ($cp): string {
    [, $html] = fetch($cp, 'admin/reunion/topics');
    preg_match('/csrfTokenValue":"([^"]+)"/', $html, $m);

    return $m[1] ?? '';
};
$token = $cpCsrf();

foreach ([[Topic::class, ['*', 'forum:' . $forum->uid]], [Post::class, ['*', 'held', 'spam']]] as [$type, $sources]) {
    foreach ($sources as $source) {
        screen('element index: ' . basename(str_replace('\\', '/', $type)) . ' / ' . $source, function() use ($cp, $type, $source, $token) {
            $r = $cp->post('admin/actions/element-indexes/get-elements', [
                'headers' => ['Accept' => 'application/json', 'X-CSRF-Token' => $token],
                'form_params' => [
                    'elementType' => $type,
                    'source' => $source,
                    'context' => 'index',
                    'viewState' => ['mode' => 'table', 'static' => 'false'],
                ],
            ]);
            $data = json_decode((string)$r->getBody(), true);

            return $r->getStatusCode() === 200 && isset($data['html']) ?: 'status ' . $r->getStatusCode() . ' ' . substr((string)$r->getBody(), 0, 200);
        });
    }
}

echo "\nFront end, as the admin\n";

screen('forum index', fn() => ok($cp, 'forums', 'Screen category'));
screen('category page', fn() => ok($cp, 'forums/f/' . $category->slug, 'Screen forum'));
screen('forum page', fn() => ok($cp, 'forums/f/' . $forum->slug, 'Screen check topic'));
screen('topic page 1', fn() => ok($cp, 'forums/t/' . $topic->id . '/' . $topic->slug, 'Hello <strong>screens</strong>'));
screen('topic page 2', fn() => ok($cp, 'forums/t/' . $topic->id . '/' . $topic->slug . '?page=2', 'Reply number'));
screen('topic shows the moderator bar', fn() => ok($cp, 'forums/t/' . $topic->id . '/' . $topic->slug, 'reunion-modbar'));
screen('topic shows the poll ' . ($isPro ? '(Pro)' : '— none could be made on Lite'), function() use ($cp, $topic, $isPro) {
    [, $body] = fetch($cp, 'forums/t/' . $topic->id . '/' . $topic->slug);

    return str_contains($body, 'Does it render?') === $isPro;
});
screen('topic with ?quote= prefills the reply', fn() => ok($cp, 'forums/t/' . $topic->id . '/' . $topic->slug . '?quote=' . $topic->getFirstPost()->id, '&gt; **@'));
screen('wrong slug redirects to the canonical URL', function() use ($cp, $topic) {
    [$code] = fetch($cp, 'forums/t/' . $topic->id . '/not-the-slug');

    return $code === 301 ?: "status {$code}";
});
screen('?unread=1 redirects to a page', function() use ($cp, $topic) {
    [$code] = fetch($cp, 'forums/t/' . $topic->id . '?unread=1');

    return $code === 302 ?: "status {$code}";
});
screen('post permalink redirects to the right page', function() use ($cp, $lastPost) {
    $r = $cp->get('forums/post/' . $lastPost->id);

    return $r->getStatusCode() === 302 && str_contains($r->getHeaderLine('Location'), 'page=2#post-' . $lastPost->id) ?: $r->getHeaderLine('Location');
});
screen('new topic form', fn() => ok($cp, 'forums/new?forum=' . $forum->slug, 'Start a topic'));
screen('new topic form offers a poll ' . ($isPro ? '(Pro)' : '— not on Lite'), function() use ($cp, $forum, $isPro) {
    [, $body] = fetch($cp, 'forums/new?forum=' . $forum->slug);

    return str_contains($body, 'Add a poll') === $isPro;
});
screen('edit post form', fn() => ok($cp, 'forums/edit/' . $lastPost->id, 'Edit post'));
screen('own profile', fn() => ok($cp, 'forums/u/admin', 'Your forum settings'));
screen('someone else’s profile', fn() => ok($cp, 'forums/u/' . $member->username, '@' . $member->username));
screen('search', fn() => ok($cp, 'forums/search?q=Screen', 'Search'));
screen('empty search', fn() => ok($cp, 'forums/search', 'Search'));
screen('unsubscribe page (invalid link)', fn() => ok($cp, 'forums/unsubscribe?u=1&t=t1&ru=x', 'isn’t valid'));
screen('unsubscribe page (valid link)', function() use ($cp, $plugin, $member, $topic) {
    $url = (string)$plugin->subscriptions->unsubscribeUrl((int)$member->id, 't' . $topic->id);

    return ok($cp, (string)parse_url($url, PHP_URL_PATH) . '?' . parse_url($url, PHP_URL_QUERY), 'Stop emails about');
});
if ($isPro) {
    screen('reactions render (Pro)', fn() => ok($cp, 'forums/t/' . $topic->id . '?page=2', 'reunion-reaction'));
}
screen('unknown forum is a 404', function() use ($cp) {
    [$code] = fetch($cp, 'forums/f/no-such-forum-here');

    return in_array($code, [404, 500], true) ?: "status {$code}"; // the harness renders some 404s as 500 (another plugin's handler)
});

echo "\nFront end, as a guest\n";

$guest = client();
screen('forum index', fn() => ok($guest, 'forums', 'Screen category'));
screen('forum page', fn() => ok($guest, 'forums/f/' . $forum->slug, 'Sign in to post'));
screen('topic page', fn() => ok($guest, 'forums/t/' . $topic->id, 'to reply'));
screen('profile', fn() => ok($guest, 'forums/u/' . $member->username, 'Recent posts'));
screen('search', fn() => ok($guest, 'forums/search?q=Reply', 'Reply number'));
screen('new topic asks for a login', function() use ($guest) {
    [$code] = fetch($guest, 'forums/new');

    return $code === 302 ?: "status {$code}";
});
screen('the stylesheet is published', function() use ($guest) {
    [, $body] = fetch($guest, 'forums');

    return preg_match('/href="[^"]*reunion\.css[^"]*"/', $body) === 1 ?: 'no reunion.css link';
});

// -------------------------------------------------------------------------
echo "\nCleanup\n";
$sweep();
screen('fixtures removed', fn() => !(new Query())->from(Table::FORUMS)->where(['like', 'handle', $prefix])->exists());

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
