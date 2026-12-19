<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use JustinHoltWeb\Reunion\Events\CheckingSpam;
use JustinHoltWeb\Reunion\Models\Settings;
use JustinHoltWeb\Reunion\Services\Spam;
use JustinHoltWeb\Reunion\Support\Signer;

/*
 | The front door: refusals (honeypot, signed stamp, throttles) and verdicts (duplicates, blocked
 | words, links from new members, moderation modes, Akismet, the CheckingSpam event).
 */

it('refuses a filled honeypot', function () {
    $w = $this->world();
    $field = $this->reunion()->getSettings()->getHoneypotField();

    expect($this->reunion()->spam->refusal([$field => 'http://spam'], $w['bob'], Spam::KIND_REPLY))->not->toBeNull();
});

it('refuses a missing, fresh or forged stamp, and accepts an aged signed one', function () {
    $w = $this->world();
    $spam = $this->reunion()->spam;
    $this->settings(['minSubmitSeconds' => 3]);

    expect($spam->refusal([], $w['bob'], Spam::KIND_REPLY))->not->toBeNull()
        ->and($spam->refusal([Spam::STAMP_FIELD => $spam->stamp()], $w['bob'], Spam::KIND_REPLY))->not->toBeNull()
        ->and($spam->refusal([Spam::STAMP_FIELD => Signer::sign((string) (time() - 10))], $w['bob'], Spam::KIND_REPLY))->toBeNull()
        ->and($spam->refusal([Spam::STAMP_FIELD => (string) (time() - 10)], $w['bob'], Spam::KIND_REPLY))->not->toBeNull();
});

it('throttles seconds between posts and topics per hour', function () {
    $w = $this->world();
    $spam = $this->reunion()->spam;
    $topic = $this->start($w['bob'], $w['general'], 'Throttle test topic')->topic;

    $this->settings(['minSecondsBetweenPosts' => 60]);
    $message = $spam->refusal([], $w['bob'], Spam::KIND_REPLY);
    expect($message)->toContain('seconds')
        ->and($this->reply($w['bob'], $topic, 'too soon')->getIsOk())->toBeFalse();

    $this->settings(['minSecondsBetweenPosts' => 0, 'maxTopicsPerHour' => 1]);
    expect($spam->refusal([], $w['bob'], Spam::KIND_TOPIC))->not->toBeNull();
});

it('lets moderators skip the throttle', function () {
    $w = $this->world();
    $this->start($w['admin'], $w['general'], 'Admin posts first');
    $this->settings(['maxPostsPerHour' => 1]);

    expect($this->reunion()->spam->refusal([], $w['admin'], Spam::KIND_REPLY))->toBeNull();
});

it('files a duplicate post as spam', function () {
    $w = $this->world();
    $topic = $this->start($w['bob'], $w['general'], 'Duplicate test')->topic;
    $this->reply($w['bob'], $topic, 'Exactly the same words');

    expect($this->reply($w['bob'], $topic, 'Exactly the same words')->state)->toBe('spam');
});

it('holds blocked words (whole words only), or files them as spam', function () {
    $w = $this->world();
    $this->settings(['blockedWords' => "viagra\nscam"]);

    expect($this->start($w['outsider'], $w['general'], 'Buy viagra here', 'cheap')->state)->toBe('pending')
        ->and($this->start($w['outsider'], $w['general'], 'Scampi recipes', 'delicious')->state)->toBe('live');

    $this->settings(['blockedWords' => 'casino', 'blockedWordsAction' => 'spam']);
    expect($this->start($w['outsider'], $w['general'], 'Online casino bonus')->state)->toBe('spam');
});

it('holds a new member’s post with too many links', function () {
    $w = $this->world();
    $newbie = $this->makeUser('newbie');
    $this->settings(['newMemberLinkLimit' => 1]);

    expect($this->start($newbie, $w['general'], 'Links galore', '[a](https://a.example) [b](https://b.example) <https://c.example>')->state)
        ->toBe('pending');
});

it('holds a new member’s first post once under first-post moderation', function () {
    $w = $this->world();
    $first = $this->makeUser('first');
    $this->settings(['moderationMode' => 'first']);

    $a = $this->start($first, $w['general'], 'My first topic here');
    $this->reunion()->moderation->setTopicState($this->freshTopic($a->topic->id), 'live', $w['admin']);
    $b = $this->start($first, $w['general'], 'My second topic here');

    expect($a->state)->toBe('pending')
        ->and($b->state)->toBe('live');
});

it('never holds a moderator', function () {
    $w = $this->world();
    $this->settings(['moderationMode' => 'all']);

    expect($this->start($w['admin'], $w['general'], 'Admin topic is live')->state)->toBe('live');
});

it('fails open when Akismet can’t be reached', function () {
    $w = $this->world();
    Http::fake(fn () => throw new ConnectionException('Could not resolve host: testkey.rest.akismet.com'));
    $this->settings(['akismetKey' => 'testkey']);

    expect($this->start($w['outsider'], $w['general'], 'Akismet down test topic', 'Plain text')->state)->toBe('live');
});

it('files what Akismet calls spam as spam', function () {
    $w = $this->world();
    Http::fake(['*.rest.akismet.com/*' => Http::response('true')]);
    $this->settings(['akismetKey' => 'testkey']);

    expect($this->start($w['outsider'], $w['general'], 'Akismet says spam', 'Plain text')->state)->toBe('spam');
});

it('lets a CheckingSpam listener tighten a verdict, but never loosen one', function () {
    $w = $this->world();

    Event::listen(CheckingSpam::class, function (CheckingSpam $event): void {
        if (str_contains($event->title, 'Event says spam')) {
            $event->state = 'spam';
            $event->reason = 'custom';
        } else {
            $event->state = 'live';
        }
    });

    expect($this->start($w['outsider'], $w['general'], 'Event says spam topic')->state)->toBe('spam');

    $this->settings(['moderationMode' => 'all']);
    expect($this->start($w['outsider'], $w['general'], 'Event tries to approve')->state)->toBe('pending');
});

it('won’t take a reserved request param as the honeypot field', function () {
    $settings = new Settings(['honeypotField' => 'action']);

    expect($settings->validate(['honeypotField']))->toBeFalse();

    $fine = new Settings(['honeypotField' => 'reunionWebsite']);
    expect($fine->validate(['honeypotField']))->toBeTrue();
});

it('keeps the counters right through all of it', function () {
    $w = $this->world();
    $topic = $this->start($w['bob'], $w['general'], 'Duplicate test')->topic;
    $this->reply($w['bob'], $topic, 'Exactly the same words');
    $this->reply($w['bob'], $topic, 'Exactly the same words');
    $this->settings(['blockedWords' => 'viagra']);
    $this->start($w['outsider'], $w['general'], 'Buy viagra here', 'cheap');

    $this->assertCountersAgree();
});
