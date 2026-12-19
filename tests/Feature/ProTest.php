<?php

declare(strict_types=1);

use CraftCms\Cms\Support\Facades\Markdown;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\Reunion\Elements\Topic;
use JustinHoltWeb\Reunion\Support\Table;

/*
 | Pro: answers, reactions, reports, polls, merge/split, trust, digest, analytics.
 */

beforeEach(function () {
    $this->w = $this->world();
});

it('lets the topic author accept an answer in a Q&A forum, and only there', function () {
    $w = $this->w;
    $moderation = $this->reunion()->moderation;
    $q = $this->start($w['alice'], $w['qa'], 'How do I do the thing?')->topic;
    $answer = $this->reply($w['bob'], $q, 'Like this.')->post;
    $elsewhere = $this->start($w['alice'], $w['general'], 'Not a question')->topic;
    $reply = $this->reply($w['bob'], $elsewhere, 'A reply outside Q&A')->post;

    expect($moderation->acceptAnswer($this->freshPost($answer->id), $w['outsider']))->toBeFalse()
        ->and($moderation->acceptAnswer($this->freshPost($answer->id), $w['alice']))->toBeTrue()
        ->and($this->freshTopic($q->id)->getIsSolved())->toBeTrue()
        ->and($moderation->acceptAnswer($this->freshPost($reply->id), $w['admin']))->toBeFalse()
        ->and($moderation->acceptAnswer($this->freshTopic($q->id)->getFirstPost(), $w['alice']))->toBeFalse()
        ->and(Topic::find()->id($q->id)->solved()->exists())->toBeTrue()
        ->and(Topic::find()->id($q->id)->solved(false)->exists())->toBeFalse();
});

it('toggles reactions, counted by SQL, never on your own post or an unknown one', function () {
    $w = $this->w;
    $reactions = $this->reunion()->reactions;
    $topic = $this->start($w['alice'], $w['qa'], 'How do I do the thing?')->topic;
    $answer = $this->reply($w['bob'], $topic, 'Like this.')->post;

    expect($reactions->toggle($this->freshPost($answer->id), $w['outsider'], 'like'))->toBeTrue()
        ->and($this->freshPost($answer->id)->reactionCount)->toBe(1)
        ->and($reactions->toggle($this->freshPost($answer->id), $w['outsider'], 'like'))->toBeFalse()
        ->and($this->freshPost($answer->id)->reactionCount)->toBe(0)
        ->and($reactions->toggle($this->freshPost($answer->id), $w['bob'], 'like'))->toBeNull()
        ->and($reactions->toggle($this->freshPost($answer->id), $w['outsider'], 'not-a-reaction'))->toBeNull();

    $reactions->toggle($this->freshPost($answer->id), $w['outsider'], 'love');
    $reactions->toggle($this->freshPost($answer->id), $w['alice'], 'love');
    $summary = $reactions->summaries([$this->freshPost($answer->id)], $w['alice']);

    expect($summary[$answer->id]['love']['count'] ?? 0)->toBe(2)
        ->and($summary[$answer->id]['love']['mine'])->toBeTrue();
});

it('takes reports once per member, holds the post at the threshold, and dismissing puts it back', function () {
    $w = $this->w;
    $reports = $this->reunion()->reports;
    $topic = $this->start($w['alice'], $w['general'], 'Notify topic', 'hello')->topic;
    $reported = $this->reply($w['bob'], $topic, 'Something people will report')->post;

    expect($reports->report($this->freshPost($reported->id), $w['alice'], 'spam'))->toBeTrue()
        ->and($reports->report($this->freshPost($reported->id), $w['alice'], 'spam'))->toBeFalse()
        ->and($reports->report($this->freshPost($reported->id), $w['bob'], 'spam'))->toBeFalse();

    $before = (int) $this->topicRow($topic->id)['postCount'];
    $reports->report($this->freshPost($reported->id), $w['outsider'], 'abuse', '<b>note</b>');

    expect($this->freshPost($reported->id)->state)->toBe('pending')
        ->and((int) $this->topicRow($topic->id)['postCount'])->toBe($before - 1)
        ->and(DB::table(Table::REPORTS)->where(['postId' => $reported->id, 'note' => 'note'])->exists())->toBeTrue()
        ->and(array_filter($reports->queue($w['admin']), fn ($item) => $item['post']->id === $reported->id))->toHaveCount(1);

    expect($reports->resolve($this->freshPost($reported->id), 'dismissed', $w['admin']))->toBeTrue()
        ->and($this->freshPost($reported->id)->state)->toBe('live')
        ->and(DB::table(Table::REPORTS)->where(['postId' => $reported->id, 'status' => 'open'])->exists())->toBeFalse();

    $this->assertCountersAgree();
});

it('makes a poll with deduped options and counts one vote per member', function () {
    $w = $this->w;
    $polls = $this->reunion()->polls;
    $topic = $this->start($w['alice'], $w['general'], 'Which colour?', 'Vote please', [
        'poll' => ['question' => 'Favourite colour?', 'options' => "Red\nGreen\n\nBlue\nRed", 'multiple' => false],
    ])->topic;

    $poll = $polls->forTopic($topic, $w['alice']);
    expect($poll)->not->toBeNull()
        ->and($poll['options'])->toHaveCount(3)
        ->and($poll['question'])->toBe('Favourite colour?');

    $ids = array_column($polls->forTopic($topic, $w['bob'])['options'], 'id');
    expect($polls->vote($topic, $w['bob'], [$ids[0]]))->toBeTrue()
        ->and($polls->vote($topic, $w['bob'], [$ids[1]]))->toBeFalse()
        ->and($polls->vote($topic, $this->makeUser('voter'), [$ids[0], $ids[1]]))->toBeFalse()
        ->and($polls->vote($topic, $w['outsider'], [999999999]))->toBeFalse();

    $poll = $polls->forTopic($topic, $w['bob']);
    expect($poll['voters'])->toBe(1)
        ->and($poll['options'][0]['votes'])->toBe(1)
        ->and($poll['options'][0]['percent'])->toBe(100)
        ->and($poll['hasVoted'])->toBeTrue();
});

it('merges a topic across forums: posts in order, subscribers along, source trashed', function () {
    $w = $this->w;
    $source = $this->start($w['alice'], $w['general'], 'Merge source', 'source body')->topic;
    $this->reply($w['bob'], $source, 'source reply');
    $target = $this->start($w['bob'], $w['other'], 'Merge target', 'target body')->topic;
    $this->reunion()->subscriptions->subscribeTopic($w['outsider'], $source);

    expect($this->reunion()->moderation->merge($this->freshTopic($source->id), $this->freshTopic($target->id), $w['admin']))->toBeTrue();

    $row = $this->topicRow($target->id);
    $merged = $this->freshTopic($source->id);
    expect((int) $row['postCount'])->toBe(3)
        ->and((int) $row['lastPosition'])->toBe(3)
        ->and($merged->trashed)->toBeTrue()
        ->and($merged->mergedIntoId)->toBe((int) $target->id)
        ->and($this->reunion()->subscriptions->isSubscribedToTopic($w['outsider'], $this->freshTopic($target->id)))->toBeTrue()
        ->and(DB::table(Table::POSTS)->where('topicId', $target->id)->orderBy('position')->pluck('position')->map(fn ($p) => (int) $p)->all())->toBe([1, 2, 3]);

    $this->assertCountersAgree();
});

it('splits chosen replies into a new topic, never the opening post', function () {
    $w = $this->w;
    $moderation = $this->reunion()->moderation;
    $source = $this->start($w['alice'], $w['general'], 'Split source', 'question')->topic;
    $s1 = $this->reply($w['bob'], $source, 'tangent one')->post;
    $s2 = $this->reply($w['alice'], $source, 'tangent two')->post;

    $new = $moderation->split($this->freshTopic($source->id), [$s1->id, $s2->id], 'The tangent', $w['other'], $w['admin']);

    expect($new)->not->toBeNull()
        ->and((int) $this->topicRow($new->id)['postCount'])->toBe(2)
        ->and($this->freshPost($s1->id)->position)->toBe(1)
        ->and((int) $this->topicRow($source->id)['postCount'])->toBe(1)
        ->and($new->forumId)->toBe((int) $w['other']->id)
        ->and($moderation->split($this->freshTopic($source->id), [$this->freshTopic($source->id)->getFirstPost()->id], 'Nope nope', null, $w['admin']))->toBeNull();

    $this->assertCountersAgree();
});

it('computes trust levels from posts and days, respects a locked level, and holds level 0', function () {
    $members = $this->reunion()->members;
    $this->settings(['trustEnabled' => true, 'trust1Posts' => 1, 'trust1Days' => 0, 'trust2Posts' => 3, 'trust2Days' => 0]);
    $u = $this->makeUser('trust');

    expect($members->computeTrustLevel($u))->toBe(0);

    $now = now()->format('Y-m-d H:i:s');
    DB::table(Table::MEMBERS)->upsert([['id' => $u->id, 'postCount' => 3, 'dateCreated' => $now, 'dateUpdated' => $now]], ['id'], ['postCount']);
    $members->reset();
    expect($members->refreshTrust($u))->toBe(2);

    $members->setTrustLevel($u, 0);
    $members->reset();
    expect($members->refreshTrust($u))->toBe(0);

    $this->settings(['trust1Posts' => 5]);
    expect($this->start($this->makeUser('trust0'), $this->w['general'], 'Trust zero topic')->state)->toBe('pending');
});

it('builds a digest of followed topics, Markdown-escaped, and claims each member once a period', function () {
    $w = $this->w;
    $target = $this->start($w['bob'], $w['other'], 'Merge target', 'target body')->topic;
    $this->reunion()->subscriptions->subscribeTopic($w['outsider'], $target);
    $this->reply($w['bob'], $this->freshTopic($target->id), 'Digest-worthy reply');
    // Reunion 6 renders a `javascript:` link to its bare text, so the brackets that must stay
    // literal in the email are typed escaped: they reach the excerpt as `[evil](https://…)`.
    $this->reply($w['bob'], $this->freshTopic($target->id), '\\[evil\\](https://evil.example/phish) \\*stars\\*');
    $hostile = $this->start($w['bob'], $w['other'], '[Locked](https://evil.example/x) **urgent**', 'Hostile title body')->topic;
    $this->reunion()->subscriptions->subscribeTopic($w['outsider'], $hostile);

    $summary = $this->reunion()->digest->summaryFor($w['outsider'], new DateTime('-1 hour'));
    // Rendered the way Craft renders the email body: the member's brackets must stay literal text.
    $html = Markdown::parse($summary, 'gfm-comment');

    expect($summary)->toContain('Merge target')
        ->toContain('Digest\\-worthy')
        ->toContain('\\[evil\\]')
        ->toContain('\\[Locked\\]')
        ->and($html)->not->toMatch('/href="(javascript|https?:\\/\\/evil)/i')
        ->and($html)->not->toContain('<strong>urgent</strong>')
        ->and($html)->not->toContain('<em>stars</em>');

    $this->reunion()->members->savePreferences($w['outsider'], null, 'daily');
    $first = $this->reunion()->digest->sendDue();
    $second = $this->reunion()->digest->sendDue();

    expect($first['sent'] + $first['empty'])->toBeGreaterThanOrEqual(1)
        ->and($second['sent'] + $second['empty'])->toBe(0);
});

it('has the analytics numbers', function () {
    $w = $this->w;
    $topic = $this->start($w['alice'], $w['general'], 'Busy topic')->topic;
    $this->reply($w['bob'], $topic, 'Busy reply');

    $overview = $this->reunion()->analytics->overview(7);

    expect($overview['posts'])->toBeGreaterThan(0)
        ->and($overview['perDay'])->toHaveCount(7)
        ->and($overview['activeMembers'])->toBeGreaterThanOrEqual(2)
        ->and($overview)->toHaveKey('unanswered');
});
