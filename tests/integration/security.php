<?php
/**
 * Reunion security checks: the trust boundaries, in process and over real HTTP.
 *
 *     docker exec -w /var/www/html ddev-plugin-testing-web php /var/www/craft-reunion/tests/integration/security.php
 *
 * In process: the Akismet key never reaches the log, member-controlled values cannot inject
 * Markdown into notification emails, and unbanning has the same limits as banning.
 *
 * Over HTTP (front end, as real signed-in members): private forums are 404s, writes need a
 * session, CSRF and a stamp, hostile bodies and titles come back inert, moderation is refused to
 * non-moderators and to moderators of other forums, and a forged forum ID cannot post into a
 * restricted forum.
 *
 * Self-cleaning; fixtures are prefixed `secreunion`. Settings change in memory only, so the web
 * requests run under the persisted defaults (3-second stamp, 15 seconds between posts) — each
 * write is made by a different member, after the stamp has aged.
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
use justinholtweb\reunion\services\Access;
use yii\base\Event;
use yii\mail\BaseMailer;
use yii\mail\MailEvent;

$passed = 0;
$failed = 0;

function check(string $label, callable $test): void
{
    global $passed, $failed;

    try {
        $result = $test();
    } catch (Throwable $e) {
        $result = get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine();
    }

    if ($result === true) {
        $passed++;
        echo "  ✓ $label\n";
    } else {
        $failed++;
        echo "  ✗ $label\n    " . (is_string($result) ? $result : var_export($result, true)) . "\n";
    }
}

function section(string $title): void
{
    echo "\n$title\n";
}

$plugin = Plugin::getInstance();
$elements = Craft::$app->getElements();

/** Collects every log message in memory, so a check can see what would have been written. */
$logTarget = new class() extends yii\log\Target {
    /** @var string[] */
    public array $lines = [];

    public function export(): void
    {
        foreach ($this->messages as $m) {
            $this->lines[] = is_string($m[0]) ? $m[0] : json_encode($m[0]);
        }
    }
};
$logTarget->exportInterval = 1;
Craft::getLogger()->dispatcher->targets['reunionSecurityCapture'] = $logTarget;
$plugin->edition = Plugin::EDITION_PRO;
$settings = $plugin->getSettings();

foreach (['minSecondsBetweenPosts' => 0, 'maxTopicsPerHour' => 0, 'maxPostsPerHour' => 0, 'minSubmitSeconds' => 0,
    'moderationMode' => 'none', 'trustEnabled' => false, 'queueNotifications' => false, 'akismetKey' => '', 'blockedWords' => '', ] as $k => $v) {
    $settings->$k = $v;
}

$prefix = 'secreunion';
$password = 'Reunion-sec-' . substr(sha1((string)__FILE__), 0, 10);

$sweep = function() use ($prefix, $elements, $plugin) {
    foreach ((new Query())->select(['id'])->from(Table::FORUMS)->where(['like', 'handle', $prefix . '%', false])->column() as $id) {
        foreach (Topic::find()->forumId($id)->status(null)->trashed(null)->all() as $t) {
            $elements->deleteElement($t, true);
        }
    }

    foreach ((new Query())->select(['id'])->from(Table::FORUMS)->where(['like', 'handle', $prefix . '%', false])->orderBy(['id' => SORT_DESC])->column() as $id) {
        Db::delete(Table::FORUMS, ['id' => $id]);
    }

    foreach (User::find()->username($prefix . '*')->status(null)->all() as $u) {
        $elements->deleteElement($u, true);
    }

    $plugin->forums->reset();
    $plugin->access->reset();
};
$sweep();

function make_user(string $name, string $password, array $permissions = []): User
{
    $user = new User(['username' => $name, 'email' => $name . '@example.test']);
    $user->newPassword = $password;

    if (!Craft::$app->getElements()->saveElement($user)) {
        throw new RuntimeException(implode(' ', $user->getErrorSummary(true)));
    }

    Craft::$app->getUsers()->activateUser($user);

    if ($permissions !== []) {
        Craft::$app->getUserPermissions()->saveUserPermissions($user->id, $permissions);
    }

    return User::find()->id($user->id)->status(null)->one();
}

function make_forum(string $handle, array $config = []): Forum
{
    $forum = new Forum(array_merge(['name' => ucfirst($handle), 'handle' => $handle, 'slug' => $handle], $config));
    Plugin::getInstance()->forums->saveForum($forum);
    Plugin::getInstance()->forums->reset();
    Plugin::getInstance()->access->reset();

    return Plugin::getInstance()->forums->getForumById($forum->id);
}

$open = make_forum($prefix . 'open');
$other = make_forum($prefix . 'other');
$members = make_forum($prefix . 'members', ['readAccess' => Forum::READ_MEMBERS]);
$private = make_forum($prefix . 'private', ['readAccess' => Forum::READ_RESTRICTED, 'postAccess' => Forum::POST_RESTRICTED]);

$global = make_user($prefix . '_global', $password, [Access::PERMISSION_MODERATE_ALL]);
$fmod = make_user($prefix . '_fmod', $password, [Access::moderatePermission($open)]);
$fmod2 = make_user($prefix . '_fmod2', $password, [Access::moderatePermission($open)]);
$amy = make_user($prefix . '_amy', $password);
$ben = make_user($prefix . '_ben', $password);
$cat = make_user($prefix . '_cat', $password);
$dan = make_user($prefix . '_dan', $password);
$insider = make_user($prefix . '_insider', $password, [Access::viewPermission($private), Access::postPermission($private)]);
$plugin->access->reset();

$openTopic = $plugin->posting->startTopic($global, $open, 'Security fixture topic', 'Fixture body ' . uniqid())->topic;
$otherTopic = $plugin->posting->startTopic($global, $other, 'Other forum topic', 'Other body ' . uniqid())->topic;
$privateTopic = $plugin->posting->startTopic($insider, $private, 'Private fixture topic', 'Private body ' . uniqid())->topic;
$membersTopic = $plugin->posting->startTopic($amy, $members, 'Members fixture topic', 'Members body ' . uniqid())->topic;

echo "Reunion security checks\n";

// -------------------------------------------------------------------------
section('Finding 1: the Akismet key never reaches the log');

check('describe() keeps the exception class and drops its message', function() use ($plugin) {
    $e = new RuntimeException('cURL error 6: Could not resolve host: sekretkey42.rest.akismet.com');
    $out = $plugin->spam->describe($e);

    return $out === 'RuntimeException' ?: $out;
});
check('the Akismet failure logged on a real (unreachable) call is redacted', function() use ($plugin, $settings, $amy, $open, $logTarget) {
    $settings->akismetKey = 'SeKret Key42'; // mixed case, and not a valid host label: the request itself fails
    $logTarget->lines = [];
    $plugin->spam->verdict($amy, $open, 'title', 'body text ' . uniqid(), 'reply');
    Craft::getLogger()->flush();
    $settings->akismetKey = '';
    $texts = $logTarget->lines;
    $akismet = array_filter($texts, static fn($t) => str_contains($t, 'Akismet'));

    if ($akismet === []) {
        return 'no Akismet log line was written (is the network reachable?)';
    }

    foreach ($texts as $t) {
        // Any case, any encoding: hosts are lower-cased in transport errors.
        if (stripos($t, 'sekret') !== false) {
            return 'key logged: ' . $t;
        }
    }

    return true;
});
check('feedback failures are redacted too', function() use ($plugin, $settings, $openTopic, $logTarget) {
    $settings->akismetKey = 'SeKret Key42'; // mixed case, and not a valid host label: the request itself fails
    $logTarget->lines = [];
    $plugin->spam->reportToAkismet($openTopic->getFirstPost(), true);
    Craft::getLogger()->flush();
    $settings->akismetKey = '';
    $feedback = array_filter($logTarget->lines, static fn($t) => str_contains($t, 'Akismet'));

    foreach ($logTarget->lines as $t) {
        // Any case, any encoding: hosts are lower-cased in transport errors.
        if (stripos($t, 'sekret') !== false) {
            return 'key logged: ' . $t;
        }
    }

    return $feedback !== [] ?: 'no feedback log line was written';
});

// -------------------------------------------------------------------------
section('Finding 2: notification emails cannot be injected through titles or names');

$captured = [];
$capture = static function(MailEvent $event) use (&$captured) {
    $email = $event->message->getSymfonyEmail();
    $html = $email->getHtmlBody();

    if (is_resource($html)) {
        $html = stream_get_contents($html);
    }

    $captured[] = ['subject' => (string)$email->getSubject(), 'html' => (string)$html, 'text' => (string)$email->getTextBody()];
    $event->isValid = false; // never actually send
};
Event::on(BaseMailer::class, BaseMailer::EVENT_BEFORE_SEND, $capture);

$evil = make_user($prefix . '_evil', $password);
$evil->firstName = '![x](https://evil.example/pixel.png) [Reset password](https://evil.example/login)';
$evil->lastName = 'https://evil.example/bare www.evil.example';
$elements->saveElement($evil);
$hostile = $plugin->posting->startTopic($evil, $open, '[Your account is locked](https://evil.example/phish) **urgent**', 'Body ' . uniqid())->topic;
$plugin->subscriptions->subscribeTopic($ben, $hostile);
$reply = $plugin->posting->reply($evil, $hostile, 'Reply ' . uniqid())->post;
$captured = [];
$plugin->notifications->sendForPost((int)$reply->id, false);

check('a notification was composed for the subscriber', fn() => $captured !== [] ?: 'nothing captured');
check('no member-supplied link survives into the email HTML', function() use (&$captured) {
    foreach ($captured as $mail) {
        if (preg_match('/href="https?:\/\/evil\.example/i', $mail['html'])) {
            return 'link in: ' . $mail['html'];
        }
    }

    return true;
});
check('bare URLs and www. hosts are not autolinked', function() use (&$captured) {
    foreach ($captured as $mail) {
        if (preg_match('/<a[^>]+evil\.example/i', $mail['html']) || preg_match('/href="[^"]*evil\.example/i', $mail['html'])) {
            return 'autolink in: ' . $mail['html'];
        }
    }

    return $captured !== [] && str_contains($captured[0]['html'], 'evil') ?: 'name not present at all';
});
check('the escape helper itself: autolink payloads stay text', function() {
    foreach (['https://evil.example', 'http://evil.example/x', 'www.evil.example', 'WWW.Evil.Example', 'ftp://evil.example', 'mailto:a@evil.example'] as $payload) {
        $html = yii\helpers\Markdown::process('Hi ' . justinholtweb\reunion\helpers\Markdown::escape($payload), 'gfm');

        if (stripos($html, '<a') !== false) {
            return "linked: {$payload} -> {$html}";
        }
    }

    return true;
});
check('no member-supplied image survives into the email HTML', function() use (&$captured) {
    foreach ($captured as $mail) {
        if (stripos($mail['html'], '<img') !== false) {
            return 'image in: ' . $mail['html'];
        }
    }

    return true;
});
check('no member-supplied emphasis survives either', function() use (&$captured) {
    foreach ($captured as $mail) {
        if (str_contains($mail['html'], '<strong>urgent</strong>')) {
            return 'emphasis rendered';
        }
    }

    return true;
});
check('the subject line carries the title as plain text', fn() => str_contains($captured[0]['subject'] ?? '', '[Your account is locked](https://evil.example/phish)') ?: ($captured[0]['subject'] ?? ''));
check('the digest escapes the same way (shared helper)', function() use ($plugin, $ben) {
    $summary = $plugin->digest->summaryFor($ben, (new DateTime())->modify('-1 hour'));
    $html = yii\helpers\Markdown::process($summary, 'gfm');

    return !preg_match('/href="https?:\/\/evil\.example/i', $html) && stripos($html, '<img') === false ?: $html;
});
Event::off(BaseMailer::class, BaseMailer::EVENT_BEFORE_SEND, $capture);

// -------------------------------------------------------------------------
section('Finding 3: unbanning has the same limits as banning');

$plugin->access->reset();
check('a banned moderator cannot unban themselves', function() use ($plugin, $fmod, $global) {
    $plugin->moderation->ban($fmod, $global, 'test', null);
    $plugin->members->reset();
    $refused = !$plugin->moderation->unban($fmod, $fmod);
    $plugin->members->reset();
    $still = $plugin->members->isBanned($fmod);

    return $refused && $still;
});
check('a banned moderator cannot ban anyone either', function() use ($plugin, $fmod, $dan) {
    $plugin->members->reset();

    return !$plugin->moderation->ban($dan, $fmod, null, null);
});
check('a forum moderator cannot lift another moderator’s ban', function() use ($plugin, $fmod, $fmod2) {
    $plugin->members->reset();

    return !$plugin->moderation->unban($fmod, $fmod2);
});
check('a global moderator can', function() use ($plugin, $fmod, $global) {
    $plugin->members->reset();
    $ok = $plugin->moderation->unban($fmod, $global);
    $plugin->members->reset();

    return $ok && !$plugin->members->isBanned($fmod);
});
check('a forum moderator cannot lift a ban a global moderator placed', function() use ($plugin, $dan, $global, $fmod) {
    $plugin->moderation->ban($dan, $global, 'by global', null);
    $plugin->members->reset();
    $refused = !$plugin->moderation->unban($dan, $fmod);
    $plugin->members->reset();

    return $refused && $plugin->members->isBanned($dan);
});
check('…but can lift one a forum moderator placed', function() use ($plugin, $dan, $global, $fmod, $fmod2) {
    $plugin->moderation->unban($dan, $global);
    $plugin->moderation->ban($dan, $fmod2, 'by forum mod', null);
    $plugin->members->reset();
    $ok = $plugin->moderation->unban($dan, $fmod);
    $plugin->members->reset();

    return $ok && !$plugin->members->isBanned($dan);
});

check('a ban whose global placer was deleted still cannot be lifted by a forum moderator', function() use ($plugin, $dan, $fmod, $password, $elements) {
    $temp = make_user('secreunion_tempglobal', $password, [Access::PERMISSION_MODERATE_ALL]);
    $plugin->access->reset();
    $plugin->moderation->ban($dan, $temp, 'placer will be deleted', null);
    $elements->deleteElement($temp, true);
    $plugin->members->reset();
    $placer = (new Query())->select(['bannedById'])->from(Table::BANS)->where(['userId' => $dan->id])->scalar();
    $refused = !$plugin->moderation->unban($dan, $fmod);
    $plugin->members->reset();
    $still = $plugin->members->isBanned($dan);
    $plugin->members->unban($dan);

    return $placer === null && $refused && $still ?: json_encode([$placer, $refused, $still]);
});
check('a ban of unknown scope (recorded before the column) fails closed', function() use ($plugin, $dan, $fmod, $fmod2) {
    $plugin->moderation->ban($dan, $fmod2, 'old ban', null);
    Db::update(Table::BANS, ['bannedByGlobal' => null], ['userId' => $dan->id], [], false);
    $plugin->members->reset();
    $refused = !$plugin->moderation->unban($dan, $fmod);
    $plugin->members->unban($dan);

    return $refused;
});
check('a global ban cannot be laundered by a forum moderator re-banning and then unbanning', function() use ($plugin, $dan, $fmod, $global) {
    $plugin->moderation->ban($dan, $global, 'global ban', null);
    $plugin->members->reset();
    $reban = $plugin->moderation->ban($dan, $fmod, 'forum re-ban', (new DateTime())->modify('+1 day'));
    $row = (new Query())->from(Table::BANS)->where(['userId' => $dan->id])->one();
    $plugin->members->reset();
    $unban = $plugin->moderation->unban($dan, $fmod);
    $plugin->members->reset();
    $still = $plugin->members->isBanned($dan);
    $plugin->members->unban($dan);

    return !$reban && !$unban && $still && (int)$row['bannedByGlobal'] === 1 && $row['expiresAt'] === null
        ?: json_encode(['reban' => $reban, 'unban' => $unban, 'still' => $still, 'row' => $row]);
});
check('even a direct service re-ban by a forum moderator keeps the global scope and the longer expiry', function() use ($plugin, $dan, $fmod, $global) {
    $plugin->members->ban($dan, $global, 'global', null);
    $plugin->members->ban($dan, $fmod, 'forum', (new DateTime())->modify('+1 day'));
    $row = (new Query())->from(Table::BANS)->where(['userId' => $dan->id])->one();
    $plugin->members->unban($dan);

    return (int)$row['bannedByGlobal'] === 1 && (int)$row['bannedById'] === (int)$global->id && $row['expiresAt'] === null ?: json_encode($row);
});
check('the scope is recorded when the ban is placed', function() use ($plugin, $dan, $fmod2, $global) {
    $plugin->moderation->ban($dan, $fmod2, null, null);
    $forum = (new Query())->select(['bannedByGlobal'])->from(Table::BANS)->where(['userId' => $dan->id])->scalar();
    $plugin->members->unban($dan);
    $plugin->moderation->ban($dan, $global, null, null);
    $globalFlag = (new Query())->select(['bannedByGlobal'])->from(Table::BANS)->where(['userId' => $dan->id])->scalar();
    $plugin->members->unban($dan);

    return (int)$forum === 0 && (int)$globalFlag === 1 ?: json_encode([$forum, $globalFlag]);
});

// -------------------------------------------------------------------------
section('Over HTTP');

$base = rtrim((string)Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), '/');

function client(): GuzzleHttp\Client
{
    global $base;

    return Craft::createGuzzleClient([
        'base_uri' => $base . '/',
        'cookies' => new CookieJar(),
        'verify' => false,
        'http_errors' => false,
        'timeout' => 120,
        'allow_redirects' => false,
    ]);
}

function csrf(GuzzleHttp\Client $client): string
{
    $r = $client->get('actions/users/session-info', ['headers' => ['Accept' => 'application/json']]);
    $data = json_decode((string)$r->getBody(), true);

    return (string)($data['csrfTokenValue'] ?? '');
}

function login(string $username, string $password): GuzzleHttp\Client
{
    $client = client();
    $r = $client->post('actions/users/login', [
        'headers' => ['Accept' => 'application/json'],
        'form_params' => ['loginName' => $username, 'password' => $password, 'CRAFT_CSRF_TOKEN' => csrf($client)],
    ]);

    if (!str_contains((string)$r->getBody(), '"user"') && !str_contains((string)$r->getBody(), '"success":true')) {
        throw new RuntimeException("login failed for {$username}: " . substr((string)$r->getBody(), 0, 200));
    }

    return $client;
}

/** The stamp from a rendered posting form; aged before use. */
function stampFrom(string $html): string
{
    preg_match('/name="reunionStamp" value="([^"]+)"/', $html, $m);

    return html_entity_decode($m[1] ?? '');
}

$guest = client();

check('guest: public topic renders', fn() => $guest->get(ltrim(parse_url((string)$openTopic->getUrl(), PHP_URL_PATH), '/'))->getStatusCode() === 200);
check('guest: restricted forum is a 404', fn() => $guest->get('forums/f/' . $private->slug)->getStatusCode() === 404 ?: 'status ' . $guest->get('forums/f/' . $private->slug)->getStatusCode());
check('guest: topic in a restricted forum is a 404', fn() => $guest->get('forums/t/' . $privateTopic->id)->getStatusCode() === 404);
check('guest: post permalink in a restricted forum is a 404', fn() => $guest->get('forums/post/' . $privateTopic->getFirstPost()->id)->getStatusCode() === 404);
check('guest: members-only forum redirects to sign in', function() use ($guest, $members) {
    $r = $guest->get('forums/f/' . $members->slug);

    return $r->getStatusCode() === 302 && str_contains($r->getHeaderLine('Location'), 'login') ?: 'status ' . $r->getStatusCode() . ' ' . $r->getHeaderLine('Location');
});
check('guest: a restricted topic title never appears in search', function() use ($guest) {
    $body = (string)$guest->get('forums/search?q=Private+fixture')->getBody();

    return !str_contains($body, 'Private fixture topic');
});
check('guest: POST reply is refused (sign-in required) and creates nothing', function() use ($guest, $openTopic) {
    $before = (int)(new Query())->from(Table::POSTS)->where(['topicId' => $openTopic->id])->count();
    $r = $guest->post('actions/reunion/post/reply', ['form_params' => ['topicId' => $openTopic->id, 'body' => 'guest reply', 'CRAFT_CSRF_TOKEN' => csrf($guest)]]);
    $after = (int)(new Query())->from(Table::POSTS)->where(['topicId' => $openTopic->id])->count();

    return in_array($r->getStatusCode(), [302, 403], true) && $before === $after ?: 'status ' . $r->getStatusCode();
});

$amyClient = login($amy->username, $password);

check('member: POST without a CSRF token is refused', function() use ($amyClient, $openTopic) {
    $r = $amyClient->post('actions/reunion/post/reply', ['form_params' => ['topicId' => $openTopic->id, 'body' => 'no csrf ' . uniqid()]]);

    return $r->getStatusCode() === 400 ?: 'status ' . $r->getStatusCode();
});
check('member: GET to a write action is refused', fn() => in_array($amyClient->get('actions/reunion/post/reply?topicId=' . $openTopic->id . '&body=x')->getStatusCode(), [400, 405], true));
check('member: a fresh stamp (form submitted instantly) is refused', function() use ($amyClient, $openTopic) {
    $page = (string)$amyClient->get('forums/t/' . $openTopic->id)->getBody();
    $before = (int)(new Query())->from(Table::POSTS)->where(['topicId' => $openTopic->id])->count();
    $amyClient->post('actions/reunion/post/reply', ['form_params' => [
        'topicId' => $openTopic->id, 'body' => 'too fast ' . uniqid(), 'reunionStamp' => stampFrom($page), 'CRAFT_CSRF_TOKEN' => csrf($amyClient),
    ]]);

    return (int)(new Query())->from(Table::POSTS)->where(['topicId' => $openTopic->id])->count() === $before;
});
check('member: honeypot filled is refused', function() use ($amyClient, $openTopic, $settings) {
    $page = (string)$amyClient->get('forums/t/' . $openTopic->id)->getBody();
    sleep(4);
    $before = (int)(new Query())->from(Table::POSTS)->where(['topicId' => $openTopic->id])->count();
    $amyClient->post('actions/reunion/post/reply', ['form_params' => [
        'topicId' => $openTopic->id, 'body' => 'honeypot ' . uniqid(), 'reunionStamp' => stampFrom($page),
        'reunionWebsite' => 'https://spam.example', 'CRAFT_CSRF_TOKEN' => csrf($amyClient),
    ]]);

    return (int)(new Query())->from(Table::POSTS)->where(['topicId' => $openTopic->id])->count() === $before;
});

$xss = "<script>alert('xss1')</script>\n\n<img src=x onerror=alert('xss2')>\n\n[click](javascript:alert('xss3'))\n\n<a href=\"javascript:alert('xss4')\">x</a>\n\n<p onmouseover=\"alert('xss5')\" style=\"position:fixed\">hover</p>\n\nSafe **bold** text";

check('member: a hostile reply posts and renders inert', function() use ($amyClient, $openTopic, $xss) {
    $page = (string)$amyClient->get('forums/t/' . $openTopic->id)->getBody();
    sleep(4);
    $r = $amyClient->post('actions/reunion/post/reply', ['form_params' => [
        'topicId' => $openTopic->id, 'body' => $xss, 'reunionStamp' => stampFrom($page), 'CRAFT_CSRF_TOKEN' => csrf($amyClient),
    ]]);

    if ($r->getStatusCode() !== 302) {
        return 'post status ' . $r->getStatusCode();
    }

    $page = (string)client()->get('forums/t/' . $openTopic->id)->getBody();
    // Only Reunion's own list: other plugins in the harness inject CSS of their own into pages.
    $html = preg_match('/<ol class="reunion-posts">(.*?)<\/ol>/s', $page, $m) ? $m[1] : '';

    foreach (["alert('xss1')</script>", "onerror=alert", "javascript:alert('xss3')\"", "href=\"javascript:", "onmouseover=", 'position:fixed'] as $needle) {
        if (str_contains($html, $needle)) {
            return "found {$needle}";
        }
    }

    return str_contains($html, '<strong>bold</strong>') ?: 'the safe part did not render';
});

$benClient = login($ben->username, $password);

check('member: a hostile title is escaped everywhere it shows', function() use ($benClient, $open) {
    $form = (string)$benClient->get('forums/new?forum=' . $open->slug)->getBody();
    sleep(4);
    $r = $benClient->post('actions/reunion/post/start-topic', ['form_params' => [
        'forumId' => $open->id, 'title' => '<script>alert("title")</script> Title', 'body' => 'Title test ' . uniqid(),
        'reunionStamp' => stampFrom($form), 'CRAFT_CSRF_TOKEN' => csrf($benClient),
    ]]);
    $location = $r->getHeaderLine('Location');

    if ($r->getStatusCode() !== 302 || $location === '') {
        return 'status ' . $r->getStatusCode();
    }

    $topicPage = (string)client()->get($location)->getBody();
    $forumPage = (string)client()->get('forums/f/' . $open->slug)->getBody();

    return !str_contains($topicPage, '<script>alert("title")') && !str_contains($forumPage, '<script>alert("title")')
        && str_contains($topicPage, '&lt;script&gt;') ?: 'unescaped title';
});

$catClient = login($cat->username, $password);

check('member: a forged forumId cannot post into a restricted forum', function() use ($catClient, $open, $private) {
    $form = (string)$catClient->get('forums/new?forum=' . $open->slug)->getBody();
    sleep(4);
    $before = (int)(new Query())->from(Table::TOPICS)->where(['forumId' => $private->id])->count();
    $catClient->post('actions/reunion/post/start-topic', ['form_params' => [
        'forumId' => $private->id, 'title' => 'Sneaking in', 'body' => 'forged ' . uniqid(),
        'reunionStamp' => stampFrom($form), 'CRAFT_CSRF_TOKEN' => csrf($catClient),
    ]]);

    return (int)(new Query())->from(Table::TOPICS)->where(['forumId' => $private->id])->count() === $before;
});
check('member: replying to a restricted topic by ID is refused', function() use ($catClient, $privateTopic) {
    $r = $catClient->post('actions/reunion/post/reply', ['form_params' => ['topicId' => $privateTopic->id, 'body' => 'nope ' . uniqid(), 'CRAFT_CSRF_TOKEN' => csrf($catClient)]]);

    return $r->getStatusCode() === 404 ?: 'status ' . $r->getStatusCode();
});
check('member: the author and state cannot be set from the request', function() use ($catClient, $openTopic, $global) {
    $page = (string)$catClient->get('forums/t/' . $openTopic->id)->getBody();
    sleep(4);
    $catClient->post('actions/reunion/post/reply', ['form_params' => [
        'topicId' => $openTopic->id, 'body' => 'forged author ' . uniqid(), 'authorId' => $global->id, 'state' => 'live',
        'position' => 1, 'reunionStamp' => stampFrom($page), 'CRAFT_CSRF_TOKEN' => csrf($catClient),
    ]]);
    $row = (new Query())->from(Table::POSTS)->where(['topicId' => $openTopic->id])->orderBy(['id' => SORT_DESC])->one();

    return str_starts_with((string)$row['source'], 'forged author') && (int)$row['authorId'] !== (int)$global->id && (int)$row['position'] !== 1 ?: json_encode($row);
});
check('member: moderation actions are refused (403)', function() use ($catClient, $openTopic) {
    $r = $catClient->post('actions/reunion/moderate/close', ['form_params' => ['topicId' => $openTopic->id, 'CRAFT_CSRF_TOKEN' => csrf($catClient)]]);

    return $r->getStatusCode() === 403 && !Topic::find()->id($openTopic->id)->status(null)->one()->isClosed ?: 'status ' . $r->getStatusCode();
});
check('member: cannot edit someone else’s post', function() use ($catClient, $openTopic) {
    $first = $openTopic->getFirstPost();
    $catClient->post('actions/reunion/post/edit', ['form_params' => ['postId' => $first->id, 'body' => 'hijacked', 'CRAFT_CSRF_TOKEN' => csrf($catClient)]]);

    return Post::find()->id($first->id)->status(null)->one()->source !== 'hijacked';
});

$fmodClient = login($fmod->username, $password);

check('forum moderator: can close a topic in their forum', function() use ($fmodClient, $openTopic) {
    $r = $fmodClient->post('actions/reunion/moderate/close', ['form_params' => ['topicId' => $openTopic->id, 'closed' => 1, 'CRAFT_CSRF_TOKEN' => csrf($fmodClient)]]);
    $closed = Topic::find()->id($openTopic->id)->status(null)->one()->isClosed;
    Plugin::getInstance()->moderation->setClosed(Topic::find()->id($openTopic->id)->status(null)->one(), false, User::find()->admin(true)->one());

    return $r->getStatusCode() === 302 && $closed ?: 'status ' . $r->getStatusCode();
});
check('forum moderator: refused in another forum (403)', function() use ($fmodClient, $otherTopic) {
    $r = $fmodClient->post('actions/reunion/moderate/close', ['form_params' => ['topicId' => $otherTopic->id, 'CRAFT_CSRF_TOKEN' => csrf($fmodClient)]]);

    return $r->getStatusCode() === 403 && !Topic::find()->id($otherTopic->id)->status(null)->one()->isClosed;
});
check('forum moderator: an unhashed redirect param is not followed', function() use ($fmodClient, $openTopic) {
    $r = $fmodClient->post('actions/reunion/moderate/stick', ['form_params' => [
        'topicId' => $openTopic->id, 'stickiness' => 1, 'redirect' => 'https://evil.example/', 'CRAFT_CSRF_TOKEN' => csrf($fmodClient),
    ]]);

    return !str_contains($r->getHeaderLine('Location'), 'evil.example') ?: $r->getHeaderLine('Location');
});
check('forum moderator: cannot lift a global moderator’s ban over HTTP', function() use ($fmodClient, $dan, $global, $plugin) {
    $plugin->moderation->ban($dan, $global, 'http test', null);
    $r = $fmodClient->post('actions/reunion/moderate/unban', ['form_params' => ['userId' => $dan->id, 'CRAFT_CSRF_TOKEN' => csrf($fmodClient)]]);
    $plugin->members->reset();
    $still = $plugin->members->isBanned($dan);
    $plugin->members->unban($dan);

    return $r->getStatusCode() === 403 && $still ?: 'status ' . $r->getStatusCode();
});

check('unsubscribe link with a bad signature does nothing', function() use ($ben, $hostile, $plugin) {
    $r = client()->get('forums/unsubscribe?u=' . $ben->id . '&t=t' . $hostile->id . '&ru=' . str_repeat('a', 64));

    return $r->getStatusCode() === 200 && str_contains((string)$r->getBody(), 'isn’t valid') && $plugin->subscriptions->isSubscribedToTopic($ben, $hostile);
});

// -------------------------------------------------------------------------
section('Template conventions');

check('no inline style= in control panel templates', function() {
    $bad = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator('/var/www/craft-reunion/src/templates')) as $file) {
        if ($file->getExtension() === 'twig' && !str_contains($file->getPathname(), '/_site/') && preg_match('/\sstyle=/', (string)file_get_contents($file->getPathname()))) {
            $bad[] = basename($file->getPathname());
        }
    }

    return $bad === [] ?: implode(', ', $bad);
});
check('no <form> nested in a fullPageForm template', function() {
    $bad = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator('/var/www/craft-reunion/src/templates')) as $file) {
        $src = $file->getExtension() === 'twig' ? (string)file_get_contents($file->getPathname()) : '';

        if (str_contains($src, 'fullPageForm') && str_contains($src, '<form')) {
            $bad[] = basename($file->getPathname());
        }
    }

    return $bad === [] ?: implode(', ', $bad);
});
check('only post.body is printed raw in the shipped front end', function() {
    $bad = [];

    foreach (glob('/var/www/craft-reunion/src/templates/_site/*.twig') as $file) {
        if (preg_match('/\|\s*raw/', (string)file_get_contents($file))) {
            $bad[] = basename($file);
        }
    }

    return $bad === [] ?: implode(', ', $bad);
});

// -------------------------------------------------------------------------
section('Cleanup');
$sweep();
check('fixtures removed', fn() => User::find()->username($prefix . '*')->status(null)->count() === 0 && !(new Query())->from(Table::FORUMS)->where(['like', 'handle', $prefix])->exists());

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
