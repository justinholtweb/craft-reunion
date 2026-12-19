<?php

declare(strict_types=1);

use CraftCms\Cms\SystemMessage\Mailables\SystemMessageMailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use JustinHoltWeb\Reunion\Services\Notifications;
use JustinHoltWeb\Reunion\Support\Table;

/*
 | Who hears about what. `sendForPost()` returns message key => recipients, which is what the
 | Craft 5 checks asserted; the mail itself goes to Mail::fake(), where the system message is
 | asserted too.
 */

beforeEach(function () {
    $this->w = $this->world();
    $this->topic = $this->start($this->w['alice'], $this->w['general'], 'Notify topic', 'hello')->topic;
});

it('emails the subscribed author about a reply, not the replier', function () {
    Mail::fake();
    $post = $this->reply($this->w['bob'], $this->topic, 'A reply for alice')->post;

    // Sent inline by reply() (queueNotifications is off)…
    Mail::assertSent(SystemMessageMailable::class, fn (SystemMessageMailable $m) => $m->key === Notifications::MESSAGE_NEW_REPLY && $m->hasTo($this->w['alice']->email));
    Mail::assertNotSent(SystemMessageMailable::class, fn (SystemMessageMailable $m) => $m->hasTo($this->w['bob']->email));

    // …and the same answer when worked out again.
    $sent = $this->reunion()->notifications->sendForPost((int) $post->id, false);
    expect($sent[Notifications::MESSAGE_NEW_REPLY] ?? [])->toContain((int) $this->w['alice']->id)
        ->not->toContain((int) $this->w['bob']->id);
});

it('tells forum subscribers about new topics in sub-forums', function () {
    $this->reunion()->subscriptions->subscribeForum($this->w['outsider'], $this->w['general']);
    $r = $this->start($this->w['bob'], $this->w['sub'], 'Sub forum news');

    $sent = $this->reunion()->notifications->sendForPost((int) $r->post->id, true);
    expect($sent[Notifications::MESSAGE_NEW_TOPIC] ?? [])->toContain((int) $this->w['outsider']->id);
});

it('skips a subscriber who can no longer read the forum', function () {
    $private = $this->start($this->w['alice'], $this->w['private'], 'Private subscription test')->topic;
    $this->reunion()->subscriptions->subscribeTopic($this->w['bob'], $private);
    $post = $this->reply($this->w['alice'], $private, 'private reply')->post;

    $sent = $this->reunion()->notifications->sendForPost((int) $post->id, false);
    expect($sent[Notifications::MESSAGE_NEW_REPLY] ?? [])->not->toContain((int) $this->w['bob']->id);
});

it('tells a mentioned member', function () {
    $post = $this->reply($this->w['bob'], $this->topic, 'Hey @'.$this->w['outsider']->username.' look')->post;

    $sent = $this->reunion()->notifications->sendForPost((int) $post->id, false);
    expect($sent[Notifications::MESSAGE_MENTION] ?? [])->toContain((int) $this->w['outsider']->id);
});

it('tells only moderators about a held post, and subscribers once it is approved', function () {
    $notifications = $this->reunion()->notifications;

    $this->settings(['moderationMode' => 'all']);
    $held = $this->reply($this->w['outsider'], $this->topic, 'held reply text')->post;
    $this->settings(['moderationMode' => 'none']);

    $sent = $notifications->sendForPost((int) $held->id, false);
    expect($sent)->toHaveKey(Notifications::MESSAGE_HELD)
        ->not->toHaveKey(Notifications::MESSAGE_NEW_REPLY);

    $this->reunion()->moderation->setPostState($this->freshPost($held->id), 'live', $this->w['admin']);
    expect($notifications->sendForPost((int) $held->id, false))->toHaveKey(Notifications::MESSAGE_NEW_REPLY);
});

it('leaves digest members to the digest (Pro)', function () {
    $this->reunion()->members->savePreferences($this->w['alice'], null, 'daily');
    $post = $this->reply($this->w['bob'], $this->topic, 'digest skip check')->post;

    $sent = $this->reunion()->notifications->sendForPost((int) $post->id, false);
    expect($sent[Notifications::MESSAGE_NEW_REPLY] ?? [])->not->toContain((int) $this->w['alice']->id);
});

it('honours a signed unsubscribe link and ignores a tampered one', function () {
    $subs = $this->reunion()->subscriptions;
    $alice = $this->w['alice'];
    $target = 't'.$this->topic->id;

    expect($subs->applyUnsubscribe((int) $alice->id, $target, str_repeat('0', 64)))->toBeFalse()
        ->and($subs->isSubscribedToTopic($alice, $this->topic))->toBeTrue()
        ->and($subs->applyUnsubscribe((int) $alice->id, 'f'.$this->w['general']->id, $subs->sign((int) $alice->id, $target)))->toBeFalse()
        ->and($subs->applyUnsubscribe((int) $alice->id, $target, $subs->sign((int) $alice->id, $target)))->toBeTrue()
        ->and($subs->isSubscribedToTopic($alice, $this->topic))->toBeFalse();
});

it('never puts the signature in the reserved `token` param', function () {
    $url = (string) $this->reunion()->subscriptions->unsubscribeUrl(1, 't1');

    expect($url)->not->toContain('token=')
        ->and($url)->toContain('ru=');
});

it('toggles favourites idempotently', function () {
    $subs = $this->reunion()->subscriptions;
    $subs->favourite($this->w['bob'], $this->topic);
    $subs->favourite($this->w['bob'], $this->topic);

    expect(DB::table(Table::FAVOURITES)->where(['userId' => $this->w['bob']->id, 'topicId' => $this->topic->id])->count())->toBe(1);

    $subs->unfavourite($this->w['bob'], $this->topic);
    expect($subs->isFavourite($this->w['bob'], $this->topic))->toBeFalse();
});

it('only moves the read position forward, and knows what is unread', function () {
    $reads = $this->reunion()->reads;
    $reads->markRead($this->w['bob'], $this->topic, 50);
    $reads->markRead($this->w['bob'], $this->topic, 2);
    expect($reads->lastReadPosition($this->w['bob'], $this->topic))->toBe(50);

    $reads->markRead($this->w['outsider'], $this->topic, 1);
    $this->reply($this->w['alice'], $this->freshTopic($this->topic->id), 'something new for outsider');
    $topic = $this->freshTopic($this->topic->id);
    expect($reads->isUnread($this->w['outsider'], $topic, $reads->positions($this->w['outsider'], [$topic])))->toBeTrue();
});
