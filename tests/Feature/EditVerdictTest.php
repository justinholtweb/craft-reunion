<?php

declare(strict_types=1);

use JustinHoltWeb\Reunion\Elements\Post;
use JustinHoltWeb\Reunion\Elements\Topic;

/*
 | An edit goes through the content checks, so approved-then-edited spam is caught. Reunion 5
 | saved edits without them.
 */

it('sends a reply edited into a blocked word to spam, and uncounts it', function () {
    $w = $this->world();
    $topic = $this->start($w['alice'], $w['general'], 'A clean topic')->topic;
    $reply = $this->reply($w['bob'], $topic, 'A perfectly normal reply')->post;
    $this->settings(['blockedWords' => 'casino', 'blockedWordsAction' => 'spam']);

    $edit = $this->reunion()->posting->editPost($w['bob'], $this->freshPost($reply->id), 'Visit my casino today');

    expect($edit->getIsOk())->toBeTrue()
        ->and($edit->state)->toBe(Post::STATE_SPAM)
        ->and($this->postRow($reply->id)['state'])->toBe(Post::STATE_SPAM)
        ->and((int) $this->topicRow($topic->id)['postCount'])->toBe(1)
        ->and((int) $this->memberRow($w['bob']->id)['postCount'])->toBe(0);

    $this->assertCountersAgree();
});

it('holds the topic when its opening post is edited into a blocked word', function () {
    $w = $this->world();
    $r = $this->start($w['alice'], $w['general'], 'A clean topic');
    $this->settings(['blockedWords' => 'casino']);

    $edit = $this->reunion()->posting->editPost($w['alice'], $this->freshPost($r->post->id), 'Now about a casino', 'A clean topic');

    expect($edit->state)->toBe(Topic::STATE_PENDING)
        ->and($this->topicRow($r->topic->id)['state'])->toBe(Topic::STATE_PENDING)
        ->and($this->postRow($r->post->id)['state'])->toBe(Post::STATE_LIVE)
        ->and((int) $this->forumRow($w['general']->id)['topicCount'])->toBe(0);
    $this->assertCountersAgree();

    // Approving the topic publishes it whole: the opening post was never held on its own.
    $this->reunion()->moderation->setTopicState($this->freshTopic($r->topic->id), Topic::STATE_LIVE, $w['admin']);
    expect(Post::find()->topicId($r->topic->id)->visibleTo($w['bob'])->count())->toBe(1);
    $this->assertCountersAgree();
});

it('leaves moderators’ edits and unchanged text alone', function () {
    $w = $this->world();
    $topic = $this->start($w['alice'], $w['general'], 'A clean topic')->topic;
    $reply = $this->reply($w['bob'], $topic, 'Same words twice')->post;
    $this->settings(['blockedWords' => 'casino']);

    // The member's own post is not a duplicate of itself.
    expect($this->reunion()->posting->editPost($w['bob'], $this->freshPost($reply->id), 'Same words twice')->state)->toBe(Post::STATE_LIVE)
        ->and($this->reunion()->posting->editPost($w['mod'], $this->freshPost($reply->id), 'A casino, quoted by a moderator')->state)->toBe(Post::STATE_LIVE);
});
