<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use JustinHoltWeb\Reunion\Models\Edition;
use JustinHoltWeb\Reunion\Support\Table;

/*
 | Lite: Pro features are refused, and nothing made on Pro is deleted or hidden — a downgrade
 | keeps what members did.
 */

it('refuses Pro features on Lite and keeps what Pro made', function () {
    $w = $this->world();
    $reunion = $this->reunion();

    // On Pro: an accepted answer, two reactions, a poll, a merge candidate.
    $q = $this->start($w['alice'], $w['qa'], 'How do I do the thing?')->topic;
    $answer = $this->reply($w['bob'], $q, 'Like this.')->post;
    $reunion->moderation->acceptAnswer($this->freshPost($answer->id), $w['alice']);
    $reunion->reactions->toggle($this->freshPost($answer->id), $w['outsider'], 'love');
    $reunion->reactions->toggle($this->freshPost($answer->id), $w['alice'], 'love');
    $pollTopic = $this->start($w['alice'], $w['general'], 'Which colour?', 'Vote please', [
        'poll' => ['question' => 'Favourite colour?', 'options' => "Red\nGreen"],
    ])->topic;
    $a = $this->start($w['alice'], $w['general'], 'Merge me')->topic;
    $b = $this->start($w['bob'], $w['general'], 'Into me')->topic;

    $this->lite();

    expect(Edition::allowsReports(false))->toBeFalse()
        ->and(Edition::allowsReports(true))->toBeTrue()
        ->and($reunion->allows('polls'))->toBeFalse()
        ->and($reunion->reports->report($this->freshPost($answer->id), $w['outsider'], 'spam'))->toBeFalse()
        ->and($reunion->reactions->toggle($this->freshPost($answer->id), $w['outsider'], 'wow'))->toBeNull()
        ->and($reunion->reactions->summaries([$this->freshPost($answer->id)], null)[$answer->id]['love']['count'] ?? 0)->toBe(2)
        ->and($reunion->moderation->acceptAnswer($this->freshPost($answer->id), $w['alice']))->toBeFalse()
        ->and($this->freshTopic($q->id)->getIsSolved())->toBeTrue()
        ->and($reunion->moderation->merge($this->freshTopic($a->id), $this->freshTopic($b->id), $w['admin']))->toBeFalse()
        ->and($this->freshTopic($a->id)->trashed)->toBeFalse();

    // No new poll, no voting, but the old results still show.
    $attempt = $this->start($w['alice'], $w['general'], 'Lite poll attempt', null, ['poll' => ['question' => 'Q?', 'options' => "a\nb"]]);
    expect($attempt->topic)->not->toBeNull()
        ->and($reunion->polls->forTopic($attempt->topic, $w['alice']))->toBeNull();

    $existing = $reunion->polls->forTopic($pollTopic, $w['outsider']);
    expect($existing)->not->toBeNull()
        ->and($existing['canVote'])->toBeFalse();
});

it('ignores digest preferences, trust levels and attachments on Lite', function () {
    $w = $this->world();
    $this->lite();
    $now = now()->format('Y-m-d H:i:s');

    DB::table(Table::MEMBERS)->upsert([['id' => $w['alice']->id, 'digest' => 'weekly', 'dateCreated' => $now, 'dateUpdated' => $now]], ['id'], ['digest']);
    $this->resetServices();

    $this->settings(['trustEnabled' => true, 'trust1Posts' => 5]);

    expect($this->reunion()->members->digestFor((int) $w['alice']->id))->toBeNull()
        ->and($this->reunion()->members->trustLevel($w['outsider']))->toBe(1)
        // Level 0 holds nothing on Lite.
        ->and($this->start($this->makeUser('fresh'), $w['general'], 'Brand new member topic')->state)->toBe('live')
        ->and($this->reunion()->attachments->isAvailable())->toBeFalse();
});
