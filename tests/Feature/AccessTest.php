<?php

declare(strict_types=1);

use JustinHoltWeb\Reunion\Elements\Post;
use JustinHoltWeb\Reunion\Elements\Topic;
use JustinHoltWeb\Reunion\Services\Access;

it('gates reading by forum setting', function () {
    $w = $this->world();
    $access = $this->reunion()->access;

    expect($access->canView($w['general'], null))->toBeTrue()
        ->and($access->canView($w['membersOnly'], null))->toBeFalse()
        ->and($access->canView($w['membersOnly'], $w['bob']))->toBeTrue()
        ->and($access->canView($w['private'], $w['alice']))->toBeTrue()
        ->and($access->canView($w['private'], $w['bob']))->toBeFalse()
        ->and($access->canView($w['private'], null))->toBeFalse()
        ->and($access->canStartTopic($w['private'], $w['alice']))->toBeTrue()
        ->and($access->canStartTopic($w['private'], $w['bob']))->toBeFalse();
});

it('hides a restricted forum’s topics and posts in SQL', function () {
    $w = $this->world();
    $secret = $this->start($w['alice'], $w['private'], 'Secret plans', 'Only for the group');
    $id = $secret->topic->id;

    expect($secret->getIsOk())->toBeTrue()
        ->and(Topic::find()->id($id)->visibleTo($w['bob'])->exists())->toBeFalse()
        ->and(Topic::find()->id($id)->visibleTo($w['alice'])->exists())->toBeTrue()
        ->and(Post::find()->topicId($id)->visibleTo($w['bob'])->exists())->toBeFalse()
        ->and(Post::find()->topicId($id)->visibleTo(null)->exists())->toBeFalse()
        ->and(array_map('intval', Topic::find()->visibleTo($w['bob'])->ids()))->not->toContain((int) $id);
});

it('fails closed on Lite: a restricted forum is for moderators only', function () {
    $w = $this->world();
    $this->lite();

    expect($this->reunion()->access->canView($w['private'], $w['alice']))->toBeFalse()
        ->and($this->reunion()->access->canView($w['private'], $w['admin']))->toBeTrue();
});

it('lets a forum moderator moderate that forum and below, and nothing else', function () {
    $w = $this->world();
    $access = $this->reunion()->access;
    $moderation = $this->reunion()->moderation;

    expect($access->canModerate($w['general'], $w['mod']))->toBeTrue()
        ->and($access->canModerate($w['sub'], $w['mod']))->toBeTrue()
        ->and($access->canModerate($w['other'], $w['mod']))->toBeFalse()
        ->and($access->canModerateEverywhere($w['mod']))->toBeFalse();

    $pin = $this->start($w['alice'], $w['general'], 'Pin me please')->topic;
    expect($moderation->setStickiness($pin, Topic::STICKY_GLOBAL, $w['mod']))->toBeFalse()
        ->and($moderation->setStickiness($this->freshTopic($pin->id), Topic::STICKY_FORUM, $w['mod']))->toBeTrue();

    $elsewhere = $this->start($w['alice'], $w['other'], 'Not the mod’s forum')->topic;
    expect($moderation->setClosed($elsewhere, true, $w['mod']))->toBeFalse();
});

it('reserves starting topics in an announcements forum, not replying', function () {
    $w = $this->world();
    $access = $this->reunion()->access;

    expect($access->canStartTopic($w['announce'], $w['bob']))->toBeFalse()
        ->and($access->canStartTopic($w['announce'], $w['admin']))->toBeTrue();

    $announcement = $this->start($w['admin'], $w['announce'], 'An announcement')->topic;
    expect($access->canReply($announcement, $w['bob']))->toBeTrue();
});

it('closes a topic to members but not to moderators', function () {
    $w = $this->world();
    $closed = $this->start($w['alice'], $w['general'], 'This will be closed')->topic;
    $this->reunion()->moderation->setClosed($closed, true, $w['mod']);

    expect($this->reunion()->access->canReply($this->freshTopic($closed->id), $w['bob']))->toBeFalse()
        ->and($this->reply($w['bob'], $this->freshTopic($closed->id), 'nope')->getIsOk())->toBeFalse()
        ->and($this->reunion()->access->canReply($this->freshTopic($closed->id), $w['mod']))->toBeTrue();
});

it('shows a held topic to its author and moderators only', function () {
    $w = $this->world();
    $this->settings(['moderationMode' => 'all']);
    $held = $this->start($w['alice'], $w['general'], 'Pending visibility')->topic;
    $this->settings(['moderationMode' => 'none']);

    expect(Topic::find()->id($held->id)->visibleTo($w['alice'])->exists())->toBeTrue()
        ->and(Topic::find()->id($held->id)->visibleTo($w['mod'])->exists())->toBeTrue()
        ->and(Topic::find()->id($held->id)->visibleTo($w['bob'])->exists())->toBeFalse()
        ->and(Topic::find()->id($held->id)->visibleTo(null)->exists())->toBeFalse();
});

it('refuses posts from banned members, and admins can’t be banned', function () {
    $w = $this->world();
    $members = $this->reunion()->members;

    $members->ban($w['bob'], $w['admin'], 'test');
    $refused = $this->start($w['bob'], $w['general'], 'Banned person topic');
    $members->unban($w['bob']);

    expect($refused->getIsOk())->toBeFalse()
        ->and($refused->refusal)->not->toBeNull()
        ->and(fn () => $members->ban($w['admin'], null))->toThrow(RuntimeException::class);
});

it('stops a forum moderator banning a global one', function () {
    $w = $this->world();
    $global = $this->makeUser('mod2', [Access::PERMISSION_MODERATE_ALL]);
    $moderation = $this->reunion()->moderation;

    expect($moderation->ban($global, $w['mod'], null, null))->toBeFalse()
        ->and($moderation->ban($w['mod'], $global, null, null))->toBeTrue()
        ->and($moderation->unban($w['mod'], $global))->toBeTrue();
});

it('lets expired bans lapse and prunes them on garbage collection', function () {
    $w = $this->world();
    $members = $this->reunion()->members;
    $members->ban($w['bob'], $w['admin'], 'short', new DateTime('-1 minute'));
    $this->resetServices();

    expect($members->isBanned($w['bob']))->toBeFalse();
    $this->reunion()->collectGarbage();
    expect($members->getBan($w['bob']))->toBeNull();
});

it('ties element authorization to moderation, and protects the opening post', function () {
    $w = $this->world();
    $r = $this->start($w['alice'], $w['general'], 'Authorize me');

    expect($this->freshTopic($r->topic->id)->canSave($w['admin']))->toBeTrue()
        ->and($this->freshTopic($r->topic->id)->canSave($w['bob']))->toBeFalse()
        ->and($this->freshPost($r->post->id)->canDelete($w['admin']))->toBeFalse();
});
