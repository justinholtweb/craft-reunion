<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table as CraftTable;
use CraftCms\Cms\Support\Facades\Elements;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\Reunion\Elements\Post;
use JustinHoltWeb\Reunion\Elements\Topic;
use JustinHoltWeb\Reunion\Support\Table;

it('starts a topic and counts it up the chain', function () {
    $w = $this->world();
    $r = $this->start($w['alice'], $w['sub'], 'First topic in sub', 'Hello **world**');
    $topic = $r->topic;

    expect($r->getIsOk())->toBeTrue()
        ->and($topic)->toBeInstanceOf(Topic::class)
        ->and($topic->state)->toBe('live')
        ->and($this->freshPost($r->post->id)->position)->toBe(1)
        ->and((string) $this->freshPost($r->post->id)->bodyHtml)->toContain('<strong>world</strong>')
        ->and((int) $this->topicRow($topic->id)['postCount'])->toBe(1)
        ->and((int) $this->topicRow($topic->id)['lastPostId'])->toBe((int) $r->post->id)
        ->and((int) $this->forumRow($w['sub']->id)['topicCount'])->toBe(1)
        ->and((int) $this->forumRow($w['sub']->id)['postCount'])->toBe(1)
        ->and((int) $this->forumRow($w['general']->id)['topicCount'])->toBe(1)
        ->and((int) $this->forumRow($w['category']->id)['postCount'])->toBe(1)
        ->and((int) $this->forumRow($w['other']->id)['topicCount'])->toBe(0)
        ->and((int) $this->forumRow($w['category']->id)['lastTopicId'])->toBe((int) $topic->id)
        ->and((int) $this->memberRow($w['alice']->id)['postCount'])->toBe(1)
        ->and((int) $this->memberRow($w['alice']->id)['topicCount'])->toBe(1)
        ->and($this->reunion()->subscriptions->isSubscribedToTopic($w['alice'], $topic))->toBeTrue();

    $this->assertCountersAgree();
});

it('numbers replies and advances the pointers', function () {
    $w = $this->world();
    $topic = $this->start($w['alice'], $w['sub'], 'First topic in sub')->topic;
    $r2 = $this->reply($w['bob'], $topic, 'A reply from bob');
    $r3 = $this->reply($w['alice'], $topic, 'And alice again');

    expect($this->freshPost($r2->post->id)->position)->toBe(2)
        ->and($this->freshPost($r3->post->id)->position)->toBe(3)
        ->and((int) $this->topicRow($topic->id)['postCount'])->toBe(3)
        ->and($this->freshTopic($topic->id)->getReplyCount())->toBe(2)
        ->and((int) $this->topicRow($topic->id)['lastPostId'])->toBe((int) $r3->post->id)
        ->and((int) $this->topicRow($topic->id)['lastPosterId'])->toBe((int) $w['alice']->id)
        ->and((int) $this->forumRow($w['category']->id)['lastPostId'])->toBe((int) $r3->post->id)
        ->and((int) $this->topicRow($topic->id)['lastPosition'])->toBe(3);

    $this->assertCountersAgree();
});

it('refuses empty bodies, short titles, long bodies and topics in categories', function () {
    $w = $this->world();
    $topic = $this->start($w['alice'], $w['sub'], 'First topic in sub')->topic;

    expect($this->reply($w['bob'], $topic, ' ')->getIsOk())->toBeFalse()
        ->and($this->start($w['alice'], $w['sub'], 'Hi')->errors)->toHaveKey('title');

    $this->settings(['maxPostLength' => 100]);
    expect($this->reply($w['bob'], $topic, str_repeat('x', 101))->errors)->toHaveKey('body')
        ->and($this->start($w['alice'], $w['category'], 'In a category')->getIsOk())->toBeFalse();
});

it('counts trash, restore and purge once each', function () {
    $w = $this->world();
    $r = $this->start($w['alice'], $w['sub'], 'First topic in sub');
    $topic = $r->topic;
    $r2 = $this->reply($w['bob'], $topic, 'A reply from bob');
    $r3 = $this->reply($w['alice'], $topic, 'And alice again');

    Elements::deleteElement($this->freshPost($r2->post->id));
    expect((int) $this->topicRow($topic->id)['postCount'])->toBe(2)
        ->and((int) $this->forumRow($w['category']->id)['postCount'])->toBe(2)
        ->and((int) $this->memberRow($w['bob']->id)['postCount'])->toBe(0)
        ->and((bool) $this->postRow($r2->post->id)['isTrashed'])->toBeTrue();

    Elements::deleteElement($this->freshPost($r3->post->id));
    expect((int) $this->topicRow($topic->id)['lastPostId'])->toBe((int) $r->post->id)
        ->and((int) $this->forumRow($w['sub']->id)['lastPostId'])->toBe((int) $r->post->id);

    Elements::restoreElement($this->freshPost($r3->post->id));
    expect((int) $this->topicRow($topic->id)['postCount'])->toBe(2)
        ->and((int) $this->topicRow($topic->id)['lastPostId'])->toBe((int) $r3->post->id);

    // Purging a post that is already in the trash must not count it a second time.
    Elements::deleteElement($this->freshPost($r2->post->id), true);
    expect((int) $this->topicRow($topic->id)['postCount'])->toBe(2)
        ->and((int) $this->memberRow($w['bob']->id)['postCount'])->toBe(0);

    $this->assertCountersAgree();
});

it('moves state by compare-and-set, so a stale approval counts once', function () {
    $w = $this->world();
    $topic = $this->start($w['alice'], $w['sub'], 'First topic in sub')->topic;
    $this->reply($w['alice'], $topic, 'Second post');
    $post = $this->reply($w['bob'], $topic, 'Another reply')->post;
    $moderation = $this->reunion()->moderation;

    expect($moderation->setPostState($this->freshPost($post->id), Post::STATE_SPAM, $w['admin']))->toBeTrue()
        ->and((int) $this->topicRow($topic->id)['postCount'])->toBe(2)
        ->and($moderation->setPostState($this->freshPost($post->id), Post::STATE_LIVE, $w['admin']))->toBeTrue()
        ->and((int) $this->topicRow($topic->id)['postCount'])->toBe(3);

    // What a second moderator's copy believed a moment ago.
    $stale = $this->freshPost($post->id);
    $stale->state = Post::STATE_SPAM;
    $this->reunion()->counters->postStateChanged($stale, Post::STATE_SPAM, Post::STATE_LIVE);
    expect((int) $this->topicRow($topic->id)['postCount'])->toBe(3);

    Elements::deleteElement($this->freshPost($post->id), true);
    expect((int) $this->topicRow($topic->id)['postCount'])->toBe(2);

    $this->assertCountersAgree();
});

it('never lets a stale topic copy clobber the counters', function () {
    $w = $this->world();
    $topic = $this->start($w['alice'], $w['sub'], 'First topic in sub')->topic;
    $this->reply($w['bob'], $topic, 'One');

    $stale = $this->freshTopic($topic->id);
    $this->reply($w['bob'], $stale, 'Lands while a moderator has the topic open');
    $stale->stickiness = Topic::STICKY_FORUM;
    expect(Elements::saveElement($stale))->toBeTrue();

    expect((int) $this->topicRow($topic->id)['postCount'])->toBe(3)
        ->and((int) $this->topicRow($topic->id)['stickiness'])->toBe(1);
});

it('takes a trashed topic and its posts out of the chain, and puts them back', function () {
    $w = $this->world();
    $topic = $this->start($w['alice'], $w['sub'], 'First topic in sub')->topic;
    $this->reply($w['bob'], $topic, 'One');
    $this->reply($w['bob'], $topic, 'Two');

    Elements::deleteElement($this->freshTopic($topic->id));
    expect((int) $this->forumRow($w['category']->id)['topicCount'])->toBe(0)
        ->and((int) $this->forumRow($w['category']->id)['postCount'])->toBe(0)
        ->and((int) $this->topicRow($topic->id)['postCount'])->toBe(3)
        ->and((int) $this->memberRow($w['alice']->id)['topicCount'])->toBe(0)
        ->and($this->forumRow($w['sub']->id)['lastPostId'])->toBeNull();

    Elements::restoreElement($this->freshTopic($topic->id));
    expect((int) $this->forumRow($w['category']->id)['topicCount'])->toBe(1)
        ->and((int) $this->forumRow($w['category']->id)['postCount'])->toBe(3);

    $this->assertCountersAgree();
});

it('moves a topic with its counts, leaving common ancestors alone', function () {
    $w = $this->world();
    $topic = $this->start($w['alice'], $w['sub'], 'First topic in sub')->topic;
    $this->reply($w['bob'], $topic, 'One');
    $this->reply($w['bob'], $topic, 'Two');
    $before = (int) $this->forumRow($w['category']->id)['postCount'];
    $moderation = $this->reunion()->moderation;

    expect($moderation->moveTopic($this->freshTopic($topic->id), $w['other'], $w['admin']))->toBeTrue()
        ->and((int) $this->forumRow($w['sub']->id)['topicCount'])->toBe(0)
        ->and((int) $this->forumRow($w['general']->id)['topicCount'])->toBe(0)
        ->and((int) $this->forumRow($w['other']->id)['topicCount'])->toBe(1)
        ->and((int) $this->forumRow($w['other']->id)['postCount'])->toBe(3)
        ->and((int) $this->forumRow($w['category']->id)['postCount'])->toBe($before)
        ->and($this->forumRow($w['sub']->id)['lastPostId'])->toBeNull()
        ->and((int) $this->forumRow($w['other']->id)['lastTopicId'])->toBe((int) $topic->id)
        ->and($moderation->moveTopic($this->freshTopic($topic->id), $w['category'], $w['admin']))->toBeFalse();

    $this->assertCountersAgree();
});

it('counts a held topic only once it is approved', function () {
    $w = $this->world();
    $this->settings(['moderationMode' => 'all']);
    $held = $this->start($w['alice'], $w['general'], 'Held for review topic')->topic;
    $this->settings(['moderationMode' => 'none']);
    $before = (int) $this->forumRow($w['category']->id)['topicCount'];

    expect($held->state)->toBe('pending');
    $this->reunion()->moderation->setTopicState($this->freshTopic($held->id), 'live', $w['admin']);
    expect((int) $this->forumRow($w['category']->id)['topicCount'])->toBe($before + 1);

    $this->assertCountersAgree();
});

it('notices corruption in the audit, and the recount repairs it', function () {
    $w = $this->world();
    $topic = $this->start($w['alice'], $w['general'], 'To be corrupted')->topic;
    $this->reply($w['bob'], $topic, 'reply');

    DB::table(Table::TOPICS)->where('id', $topic->id)->update(['postCount' => 999, 'lastPostId' => null]);
    DB::table(Table::FORUMS)->where('id', $w['general']->id)->update(['topicCount' => 0, 'postCount' => 12345]);

    expect($this->reunion()->counters->audit())->not->toBe([]);
    $stats = $this->reunion()->counters->recount();
    expect($stats['fixedTopics'])->toBeGreaterThanOrEqual(1);

    $this->assertCountersAgree();
});

it('leaves no orphaned post elements when a topic is purged', function () {
    $w = $this->world();
    $topic = $this->start($w['alice'], $w['general'], 'Doomed topic', 'body')->topic;
    $post = $this->reply($w['bob'], $topic, 'doomed reply')->post;

    Elements::deleteElement($this->freshTopic($topic->id), true);

    expect(DB::table(CraftTable::ELEMENTS)->whereIn('id', [$topic->id, $post->id])->exists())->toBeFalse();
    $this->assertCountersAgree();
});
