<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use JustinHoltWeb\Reunion\Support\Table;

it('lets the author edit within the window, keeping history, and nobody else', function () {
    $w = $this->world();
    $posting = $this->reunion()->posting;
    $topic = $this->start($w['alice'], $w['general'], 'Edit me topic', 'Original text')->topic;
    $reply = $this->reply($w['alice'], $topic, 'Original reply')->post;

    expect($posting->editPost($w['alice'], $this->freshPost($reply->id), 'Edited reply', null, 'typo')->getIsOk())->toBeTrue()
        ->and(DB::table(Table::POST_EDITS)->where(['postId' => $reply->id, 'source' => 'Original reply', 'reason' => 'typo'])->exists())->toBeTrue()
        ->and($this->freshPost($reply->id)->editCount)->toBe(1)
        ->and($this->freshPost($reply->id)->editorId)->toBe((int) $w['alice']->id)
        ->and($this->freshPost($reply->id)->source)->toBe('Edited reply')
        ->and($posting->editPost($w['bob'], $this->freshPost($reply->id), 'hijack')->getIsOk())->toBeFalse()
        ->and($this->freshPost($reply->id)->source)->toBe('Edited reply');
});

it('closes the window on the author, but never on a moderator', function () {
    $w = $this->world();
    $posting = $this->reunion()->posting;
    $topic = $this->start($w['alice'], $w['general'], 'Edit me topic', 'Original text')->topic;
    $reply = $this->reply($w['alice'], $topic, 'Original reply')->post;

    DB::table(Table::POSTS)->where('id', $reply->id)->update(['postedAt' => now()->subHours(2)->format('Y-m-d H:i:s')]);

    expect($posting->editPost($w['alice'], $this->freshPost($reply->id), 'late edit')->getIsOk())->toBeFalse()
        ->and($posting->editPost($w['admin'], $this->freshPost($reply->id), 'Moderator edit')->getIsOk())->toBeTrue()
        ->and($this->freshPost($reply->id)->source)->toBe('Moderator edit');
});

it('retitles the topic from an edit of the opening post', function () {
    $w = $this->world();
    $topic = $this->start($w['alice'], $w['general'], 'Edit me topic', 'Original text')->topic;
    $first = $this->freshTopic($topic->id)->getFirstPost();

    expect($this->reunion()->posting->editPost($w['alice'], $first, 'New opening text', 'A better title')->getIsOk())->toBeTrue()
        ->and($this->freshTopic($topic->id)->title)->toBe('A better title');
});

it('lets authors delete their own replies, not others’', function () {
    $w = $this->world();
    $posting = $this->reunion()->posting;
    $topic = $this->start($w['alice'], $w['general'], 'Edit me topic', 'Original text')->topic;
    $alices = $this->reply($w['alice'], $topic, 'Original reply')->post;
    $bobs = $this->reply($w['bob'], $this->freshTopic($topic->id), 'delete me please')->post;

    expect($posting->deletePost($w['bob'], $this->freshPost($bobs->id)))->toBeTrue()
        ->and($this->freshPost($bobs->id)->trashed)->toBeTrue()
        ->and($posting->deletePost($w['bob'], $this->freshPost($alices->id)))->toBeFalse()
        ->and($this->freshPost($alices->id)->trashed)->toBeFalse();

    $this->assertCountersAgree();
});
