<?php

declare(strict_types=1);

use CraftCms\Cms\Http\Middleware\PreventRequestForgery as CraftPreventRequestForgery;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Markdown;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use JustinHoltWeb\Reunion\Elements\Post;
use JustinHoltWeb\Reunion\Models\Forum;
use JustinHoltWeb\Reunion\Services\Access;
use JustinHoltWeb\Reunion\Support\Markdown as ReunionMarkdown;
use JustinHoltWeb\Reunion\Support\Signer;
use JustinHoltWeb\Reunion\Support\Table;

/*
 | The trust boundaries: in process (the Akismet key never reaches the log, member text can't
 | inject Markdown into email, unbanning has banning's limits) and over HTTP (private forums are
 | 404s, writes need a session, CSRF and a stamp, hostile input comes back inert, moderation is
 | refused to non-moderators and to moderators of other forums, a forged ID can't reach a
 | restricted forum).
 */

/**
 * Laravel skips CSRF checks in unit tests; this is Craft's middleware with that bypass removed,
 * for the tests that are about CSRF.
 */
class StrictRequestForgery extends CraftPreventRequestForgery
{
    protected function runningUnitTests()
    {
        return false;
    }
}

beforeEach(function () {
    // The 5.x security fixture: two open forums, members-only, restricted; a global moderator,
    // two moderators of `open`, members, and a permitted insider.
    $this->resetServices();
    $f = fn (string $handle, array $config = []) => $this->makeForum($handle, $config);
    $this->open = $f('open');
    $this->other = $f('other');
    $this->members = $f('members', ['readAccess' => Forum::READ_MEMBERS]);
    $this->private = $f('private', ['readAccess' => Forum::READ_RESTRICTED, 'postAccess' => Forum::POST_RESTRICTED]);

    $this->global = $this->makeUser('global', [Access::PERMISSION_MODERATE_ALL]);
    $this->fmod = $this->makeUser('fmod', [Access::moderatePermission($this->open)]);
    $this->fmod2 = $this->makeUser('fmod2', [Access::moderatePermission($this->open)]);
    $this->amy = $this->makeUser('amy');
    $this->ben = $this->makeUser('ben');
    $this->cat = $this->makeUser('cat');
    $this->dan = $this->makeUser('dan');
    $this->insider = $this->makeUser('insider', [Access::viewPermission($this->private), Access::postPermission($this->private)]);

    $posting = $this->reunion()->posting;
    $this->openTopic = $posting->startTopic($this->global, $this->open, 'Security fixture topic', 'Fixture body '.uniqid())->topic;
    $this->otherTopic = $posting->startTopic($this->global, $this->other, 'Other forum topic', 'Other body '.uniqid())->topic;
    $this->privateTopic = $posting->startTopic($this->insider, $this->private, 'Private fixture topic', 'Private body '.uniqid())->topic;
    $this->membersTopic = $posting->startTopic($this->amy, $this->members, 'Members fixture topic', 'Members body '.uniqid())->topic;
});

function reunionPostCount(int $topicId): int
{
    return DB::table(Table::POSTS)->where('topicId', $topicId)->count();
}

// Finding 1: the Akismet key never reaches the log
// -------------------------------------------------------------------------

it('describes an exception by its class, never its message', function () {
    $e = new RuntimeException('cURL error 6: Could not resolve host: sekretkey42.rest.akismet.com');

    expect($this->reunion()->spam->describe($e))->toBe('RuntimeException');
});

it('never logs the Akismet key when Akismet can’t be reached, or refuses feedback', function () {
    $lines = [];
    Event::listen(MessageLogged::class, function (MessageLogged $m) use (&$lines): void {
        $lines[] = $m->message.' '.json_encode($m->context);
    });
    // Transport errors quote the host — the key — lower-cased.
    Http::fake(fn () => throw new ConnectionException('cURL error 6: Could not resolve host: sekret key42.rest.akismet.com'));
    $this->settings(['akismetKey' => 'SeKret Key42']);

    $this->reunion()->spam->verdict($this->amy, $this->open, 'title', 'body text '.uniqid(), 'reply');
    $this->reunion()->spam->reportToAkismet($this->openTopic->getFirstPost(), true);

    Http::fake(['*' => Http::response('boom sekret', 500)]);
    $this->reunion()->spam->verdict($this->amy, $this->open, 'title', 'body text '.uniqid(), 'reply');

    expect(array_filter($lines, fn ($l) => str_contains($l, 'Akismet')))->toHaveCount(3);

    foreach ($lines as $line) {
        expect(stripos($line, 'sekret'))->toBeFalse();
    }
});

// Finding 2: notification emails can't be injected through titles or names
// -------------------------------------------------------------------------

it('keeps member-controlled names and titles inert in the email Craft actually sends', function () {
    // The real mailer, with every message captured and vetoed in MessageSending.
    Mail::swap(Mail::getFacadeRoot()->manager);
    $captured = [];
    Event::listen(MessageSending::class, function (MessageSending $event) use (&$captured) {
        $captured[] = [
            'subject' => (string) $event->message->getSubject(),
            'html' => (string) $event->message->getHtmlBody(),
            'text' => (string) $event->message->getTextBody(),
            'to' => $event->message->getTo()[0]->getAddress(),
        ];

        return false;
    });

    $evil = $this->makeUser('evil');
    $evil->firstName = '![x](https://evil.example/pixel.png) [Reset password](https://evil.example/login)';
    $evil->lastName = 'https://evil.example/bare www.evil.example';
    Elements::saveElement($evil);
    $evil = $this->freshUser($evil->id);

    $hostile = $this->reunion()->posting->startTopic($evil, $this->open, '[Your account is locked](https://evil.example/phish) **urgent**', 'Body '.uniqid())->topic;
    $this->reunion()->subscriptions->subscribeTopic($this->ben, $hostile);
    $reply = $this->reunion()->posting->reply($evil, $hostile, 'Reply '.uniqid())->post;
    $captured = [];
    $sent = $this->reunion()->notifications->sendForPost((int) $reply->id, false);

    // Vetoed, so not counted as sent; but composed for the subscriber.
    expect($sent)->toBe([])
        ->and($captured)->not->toBe([])
        ->and(array_column($captured, 'to'))->toContain($this->ben->email);

    foreach ($captured as $mail) {
        expect($mail['html'])->not->toMatch('/href="[^"]*evil\.example/i')
            ->not->toMatch('/<a[^>]+evil\.example/i')
            // Laravel's mail layout has a logo of its own; no image of the member's.
            ->not->toMatch('/<img[^>]+evil\.example/i')
            ->not->toContain('<strong>urgent</strong>');
    }

    expect($captured[0]['html'])->toContain('evil')
        ->and($captured[0]['subject'])->toContain('[Your account is locked](https://evil.example/phish)');

    // The digest goes through the same helper.
    $html = Markdown::parse($this->reunion()->digest->summaryFor($this->ben, new DateTime('-1 hour')), 'gfm-comment');
    expect($html)->not->toMatch('/href="https?:\/\/evil\.example/i')
        ->not->toMatch('/<img/i');
});

it('keeps autolink payloads as text through the escape helper', function () {
    foreach (['https://evil.example', 'http://evil.example/x', 'www.evil.example', 'WWW.Evil.Example', 'ftp://evil.example', 'mailto:a@evil.example', 'a@evil.example'] as $payload) {
        expect(Markdown::parse('Hi '.ReunionMarkdown::escape($payload), 'gfm-comment'))->not->toMatch('/<a/i');
    }
});

// Finding 3: unbanning has the same limits as banning
// -------------------------------------------------------------------------

it('stops a banned moderator unbanning themselves or banning anyone', function () {
    $moderation = $this->reunion()->moderation;
    $members = $this->reunion()->members;

    $moderation->ban($this->fmod, $this->global, 'test', null);
    $members->reset();

    expect($moderation->unban($this->fmod, $this->fmod))->toBeFalse();
    $members->reset();
    expect($members->isBanned($this->fmod))->toBeTrue()
        ->and($moderation->ban($this->dan, $this->fmod, null, null))->toBeFalse()
        ->and($moderation->unban($this->fmod, $this->fmod2))->toBeFalse();

    $members->reset();
    expect($moderation->unban($this->fmod, $this->global))->toBeTrue();
    $members->reset();
    expect($members->isBanned($this->fmod))->toBeFalse();
});

it('lets a forum moderator lift a forum moderator’s ban, not a global one', function () {
    $moderation = $this->reunion()->moderation;
    $members = $this->reunion()->members;

    $moderation->ban($this->dan, $this->global, 'by global', null);
    $members->reset();
    expect($moderation->unban($this->dan, $this->fmod))->toBeFalse();
    $members->reset();
    expect($members->isBanned($this->dan))->toBeTrue();

    $moderation->unban($this->dan, $this->global);
    $moderation->ban($this->dan, $this->fmod2, 'by forum mod', null);
    $members->reset();
    expect($moderation->unban($this->dan, $this->fmod))->toBeTrue();
    $members->reset();
    expect($members->isBanned($this->dan))->toBeFalse();
});

it('fails closed when the global placer was deleted, or the scope is unknown', function () {
    $moderation = $this->reunion()->moderation;
    $members = $this->reunion()->members;

    $temp = $this->makeUser('tempglobal', [Access::PERMISSION_MODERATE_ALL]);
    $moderation->ban($this->dan, $temp, 'placer will be deleted', null);
    Elements::deleteElement($temp, true);
    $members->reset();

    expect(DB::table(Table::BANS)->where('userId', $this->dan->id)->value('bannedById'))->toBeNull()
        ->and($moderation->unban($this->dan, $this->fmod))->toBeFalse();
    $members->reset();
    expect($members->isBanned($this->dan))->toBeTrue();
    $members->unban($this->dan);

    // A ban recorded before the scope column existed.
    $moderation->ban($this->dan, $this->fmod2, 'old ban', null);
    DB::table(Table::BANS)->where('userId', $this->dan->id)->update(['bannedByGlobal' => null]);
    $members->reset();
    expect($moderation->unban($this->dan, $this->fmod))->toBeFalse();
});

it('can’t launder a global ban through a forum moderator’s re-ban', function () {
    $moderation = $this->reunion()->moderation;
    $members = $this->reunion()->members;

    $moderation->ban($this->dan, $this->global, 'global ban', null);
    $members->reset();
    $reban = $moderation->ban($this->dan, $this->fmod, 'forum re-ban', new DateTime('+1 day'));
    $row = (array) DB::table(Table::BANS)->where('userId', $this->dan->id)->first();
    $members->reset();
    $unban = $moderation->unban($this->dan, $this->fmod);
    $members->reset();

    expect($reban)->toBeFalse()
        ->and($unban)->toBeFalse()
        ->and($members->isBanned($this->dan))->toBeTrue()
        ->and((int) $row['bannedByGlobal'])->toBe(1)
        ->and($row['expiresAt'])->toBeNull();
    $members->unban($this->dan);

    // Even straight through the service: the scope stays global and the longer expiry wins.
    $members->ban($this->dan, $this->global, 'global', null);
    $members->ban($this->dan, $this->fmod, 'forum', new DateTime('+1 day'));
    $row = (array) DB::table(Table::BANS)->where('userId', $this->dan->id)->first();

    expect((int) $row['bannedByGlobal'])->toBe(1)
        ->and((int) $row['bannedById'])->toBe((int) $this->global->id)
        ->and($row['expiresAt'])->toBeNull();
});

it('records the scope when the ban is placed', function () {
    $moderation = $this->reunion()->moderation;
    $members = $this->reunion()->members;

    $moderation->ban($this->dan, $this->fmod2, null, null);
    $byForum = DB::table(Table::BANS)->where('userId', $this->dan->id)->value('bannedByGlobal');
    $members->unban($this->dan);
    $moderation->ban($this->dan, $this->global, null, null);
    $byGlobal = DB::table(Table::BANS)->where('userId', $this->dan->id)->value('bannedByGlobal');

    expect((int) $byForum)->toBe(0)
        ->and((int) $byGlobal)->toBe(1);
});

// Over HTTP: reading
// -------------------------------------------------------------------------

it('serves guests the public topic, and 404s for anything restricted', function () {
    $this->get((string) $this->openTopic->getUrl())->assertOk()->assertSee('Security fixture topic');
    $this->get('/forums/f/'.$this->private->slug)->assertNotFound();
    $this->get('/forums/t/'.$this->privateTopic->id)->assertNotFound();
    $this->get('/forums/post/'.$this->privateTopic->getFirstPost()->id)->assertNotFound();

    // A permitted member sees it.
    $this->actingAs($this->insider)->get('/forums/t/'.$this->privateTopic->id)->assertOk()->assertSee('Private fixture topic');
});

it('sends a guest to sign in for a members-only forum', function () {
    $response = $this->get('/forums/f/'.$this->members->slug);

    $response->assertRedirect();
    expect($response->headers->get('Location'))->toContain('login');
});

it('never shows a restricted topic title in search', function () {
    $this->get('/forums/search?q=Private+fixture')->assertOk()->assertDontSee('Private fixture topic');
    $this->actingAs($this->cat)->get('/forums/search?q=Private+fixture')->assertOk()->assertDontSee('Private fixture topic');
});

// Over HTTP: writing
// -------------------------------------------------------------------------

it('refuses a guest’s reply and creates nothing', function () {
    $before = reunionPostCount($this->openTopic->id);
    $response = $this->post('/actions/reunion/post/reply', ['topicId' => $this->openTopic->id, 'body' => 'guest reply']);

    expect($response->status())->toBeIn([302, 401, 403])
        ->and(reunionPostCount($this->openTopic->id))->toBe($before);
});

it('refuses a write without a CSRF token, and a write by GET', function () {
    $this->app->bind(PreventRequestForgery::class, StrictRequestForgery::class);
    $before = reunionPostCount($this->openTopic->id);

    $this->actingAs($this->amy)
        ->post('/actions/reunion/post/reply', ['topicId' => $this->openTopic->id, 'body' => 'no csrf '.uniqid()])
        ->assertStatus(419);
    expect(reunionPostCount($this->openTopic->id))->toBe($before);

    // With the session's token the same request goes through.
    $this->actingAs($this->amy)
        ->withSession(['_token' => 'reunion-test-token'])
        ->post('/actions/reunion/post/reply', ['topicId' => $this->openTopic->id, 'body' => 'with csrf '.uniqid(), '_token' => 'reunion-test-token'])
        ->assertRedirect();
    expect(reunionPostCount($this->openTopic->id))->toBe($before + 1);

    // 5.x answered 400/405; here Craft's catch-all site route answers a GET first, with a 404.
    $status = $this->actingAs($this->amy)->get('/actions/reunion/post/reply?topicId='.$this->openTopic->id.'&body=x')->status();
    expect($status)->toBeIn([404, 405])
        ->and(reunionPostCount($this->openTopic->id))->toBe($before + 1);
});

it('refuses a form submitted instantly, and a filled honeypot', function () {
    $this->settings(['minSubmitSeconds' => 3]);
    $before = reunionPostCount($this->openTopic->id);

    $page = $this->actingAs($this->amy)->get('/forums/t/'.$this->openTopic->id)->assertOk()->getContent();
    preg_match('/name="reunionStamp" value="([^"]+)"/', (string) $page, $m);
    $stamp = html_entity_decode($m[1] ?? '');
    expect($stamp)->not->toBe('');

    $this->actingAs($this->amy)->post('/actions/reunion/post/reply', [
        'topicId' => $this->openTopic->id, 'body' => 'too fast '.uniqid(), 'reunionStamp' => $stamp,
    ]);
    expect(reunionPostCount($this->openTopic->id))->toBe($before);

    // A stamp aged past the minimum is accepted — unless the honeypot is filled.
    $stamp = Signer::sign((string) (time() - 10));
    $this->actingAs($this->amy)->post('/actions/reunion/post/reply', [
        'topicId' => $this->openTopic->id, 'body' => 'honeypot '.uniqid(), 'reunionStamp' => $stamp, 'reunionWebsite' => 'https://spam.example',
    ]);
    expect(reunionPostCount($this->openTopic->id))->toBe($before);

    $this->actingAs($this->amy)->post('/actions/reunion/post/reply', [
        'topicId' => $this->openTopic->id, 'body' => 'aged and honest '.uniqid(), 'reunionStamp' => $stamp,
    ])->assertRedirect();
    expect(reunionPostCount($this->openTopic->id))->toBe($before + 1);
});

it('renders a hostile reply inert', function () {
    $xss = "<script>alert('xss1')</script>\n\n<img src=x onerror=alert('xss2')>\n\n[click](javascript:alert('xss3'))\n\n<a href=\"javascript:alert('xss4')\">x</a>\n\n<p onmouseover=\"alert('xss5')\" style=\"position:fixed\">hover</p>\n\nSafe **bold** text";

    $this->actingAs($this->amy)
        ->post('/actions/reunion/post/reply', ['topicId' => $this->openTopic->id, 'body' => $xss])
        ->assertRedirect();

    auth()->logout();
    $page = (string) $this->get('/forums/t/'.$this->openTopic->id)->assertOk()->getContent();
    $html = preg_match('/<ol class="reunion-posts">(.*?)<\/ol>/s', $page, $m) ? $m[1] : '';

    expect($html)->toContain('<strong>bold</strong>');

    // Markup only: Reunion 6 shows the typed HTML as escaped text, which is harmless.
    preg_match_all('/<[^>]*>/', $html, $tags);
    $markup = implode(' ', $tags[0]);

    foreach (['<script', 'onerror=', 'onmouseover=', 'javascript:', 'position:fixed', 'style='] as $needle) {
        expect($markup)->not->toContain($needle);
    }
});

it('escapes a hostile title everywhere it shows', function () {
    $response = $this->actingAs($this->ben)->post('/actions/reunion/post/start-topic', [
        'forumId' => $this->open->id, 'title' => '<script>alert("title")</script> Title', 'body' => 'Title test '.uniqid(),
    ]);
    $response->assertRedirect();

    auth()->logout();
    $topicPage = (string) $this->get((string) $response->headers->get('Location'))->assertOk()->getContent();
    $forumPage = (string) $this->get('/forums/f/'.$this->open->slug)->assertOk()->getContent();

    expect($topicPage)->not->toContain('<script>alert("title")')
        ->and($forumPage)->not->toContain('<script>alert("title")')
        ->and($topicPage)->toContain('&lt;script&gt;');
});

it('won’t let a forged forumId or topicId reach a restricted forum', function () {
    $before = DB::table(Table::TOPICS)->where('forumId', $this->private->id)->count();

    $this->actingAs($this->cat)->post('/actions/reunion/post/start-topic', [
        'forumId' => $this->private->id, 'title' => 'Sneaking in', 'body' => 'forged '.uniqid(),
    ]);
    expect(DB::table(Table::TOPICS)->where('forumId', $this->private->id)->count())->toBe($before);

    $this->actingAs($this->cat)
        ->post('/actions/reunion/post/reply', ['topicId' => $this->privateTopic->id, 'body' => 'nope '.uniqid()])
        ->assertNotFound();
});

it('never takes the author, state or position from the request', function () {
    $this->actingAs($this->cat)->post('/actions/reunion/post/reply', [
        'topicId' => $this->openTopic->id, 'body' => 'forged author '.uniqid(), 'authorId' => $this->global->id, 'state' => 'live', 'position' => 1,
    ])->assertRedirect();

    $row = (array) DB::table(Table::POSTS)->where('topicId', $this->openTopic->id)->orderByDesc('id')->first();

    expect((string) $row['source'])->toStartWith('forged author')
        ->and((int) $row['authorId'])->toBe((int) $this->cat->id)
        ->and((int) $row['position'])->not->toBe(1);
});

it('refuses moderation to a member, and editing someone else’s post', function () {
    $this->actingAs($this->cat)
        ->post('/actions/reunion/moderate/close', ['topicId' => $this->openTopic->id])
        ->assertForbidden();
    expect($this->freshTopic($this->openTopic->id)->isClosed)->toBeFalse();

    $first = $this->openTopic->getFirstPost();
    $this->actingAs($this->cat)->post('/actions/reunion/post/edit', ['postId' => $first->id, 'body' => 'hijacked']);
    expect($this->freshPost($first->id)->source)->not->toBe('hijacked');
});

it('lets a forum moderator close a topic in their forum, and nowhere else', function () {
    $this->actingAs($this->fmod)
        ->post('/actions/reunion/moderate/close', ['topicId' => $this->openTopic->id, 'closed' => 1])
        ->assertRedirect();
    expect($this->freshTopic($this->openTopic->id)->isClosed)->toBeTrue();

    $this->actingAs($this->fmod)
        ->post('/actions/reunion/moderate/close', ['topicId' => $this->otherTopic->id])
        ->assertForbidden();
    expect($this->freshTopic($this->otherTopic->id)->isClosed)->toBeFalse();
});

it('doesn’t follow an unhashed redirect param', function () {
    $response = $this->actingAs($this->fmod)->post('/actions/reunion/moderate/stick', [
        'topicId' => $this->openTopic->id, 'stickiness' => 1, 'redirect' => 'https://evil.example/',
    ]);

    expect((string) $response->headers->get('Location'))->not->toContain('evil.example');
});

it('won’t let a forum moderator lift a global moderator’s ban over HTTP', function () {
    $this->reunion()->moderation->ban($this->dan, $this->global, 'http test', null);

    $this->actingAs($this->fmod)
        ->post('/actions/reunion/moderate/unban', ['userId' => $this->dan->id])
        ->assertForbidden();

    $this->reunion()->members->reset();
    expect($this->reunion()->members->isBanned($this->dan))->toBeTrue();
});

it('ignores an unsubscribe link with a bad signature', function () {
    $this->reunion()->subscriptions->subscribeTopic($this->ben, $this->openTopic);

    $this->get('/forums/unsubscribe?u='.$this->ben->id.'&t=t'.$this->openTopic->id.'&ru='.str_repeat('a', 64))
        ->assertOk()
        ->assertSee('isn’t valid');
    $this->post('/forums/unsubscribe', ['u' => $this->ben->id, 't' => 't'.$this->openTopic->id, 'ru' => str_repeat('a', 64)]);

    expect($this->reunion()->subscriptions->isSubscribedToTopic($this->ben, $this->openTopic))->toBeTrue();
});

// Template conventions
// -------------------------------------------------------------------------

it('keeps the templates to the conventions that keep them safe', function () {
    $root = dirname(__DIR__, 2).'/resources';
    $styled = $nested = $raw = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/templates')) as $file) {
        if ($file->getExtension() !== 'twig') {
            continue;
        }

        $source = (string) file_get_contents($file->getPathname());

        if (preg_match('/\sstyle=/', $source)) {
            $styled[] = $file->getFilename();
        }

        if (str_contains($source, 'fullPageForm') && str_contains($source, '<form')) {
            $nested[] = $file->getFilename();
        }
    }

    foreach (glob($root.'/site/*.twig') ?: [] as $file) {
        // `post.body` is the only raw output, and it is an HtmlString, so no `|raw` filter at all.
        if (preg_match('/\|\s*raw\b/', (string) file_get_contents($file))) {
            $raw[] = basename($file);
        }
    }

    expect($styled)->toBe([])
        ->and($nested)->toBe([])
        ->and($raw)->toBe([]);
});
