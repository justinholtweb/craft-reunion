<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Services;

use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\User\Elements\User;
use DateTime;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\Reunion\Elements\Topic;
use JustinHoltWeb\Reunion\Models\Edition;
use JustinHoltWeb\Reunion\Reunion;
use JustinHoltWeb\Reunion\Support\Db as ReunionDb;
use JustinHoltWeb\Reunion\Support\Table;
use RuntimeException;
use Throwable;

/**
 * Polls (Pro): one per topic, made with the topic, single or multiple choice, optionally closing.
 *
 * Votes are rows with a unique `(optionId, userId)`, and single-choice polls refuse a second vote
 * in the same poll. Results are counted at render time — a poll has a handful of options and the
 * `(pollId, userId)` index makes it cheap — so there is no tally to drift.
 */
class Polls
{
    public const int MAX_OPTIONS = 10;

    /** @param array<string, mixed> $data question, options (array or newline list), multiple, closesAt */
    public function createForTopic(User $user, Topic $topic, array $data): ?int
    {
        if (! Edition::allowsPolls(Reunion::getInstance()->isPro()) || $topic->authorId !== (int) $user->id) {
            return null;
        }

        $question = mb_substr(trim(strip_tags((string) ($data['question'] ?? ''))), 0, 255);
        $options = $data['options'] ?? [];

        if (is_string($options)) {
            $options = preg_split('/\R/', $options) ?: [];
        }

        $options = array_values(array_unique(array_filter(array_map(
            static fn ($o) => mb_substr(trim(strip_tags(is_scalar($o) ? (string) $o : '')), 0, 255),
            (array) $options,
        ), static fn ($o) => $o !== '')));
        $options = array_slice($options, 0, self::MAX_OPTIONS);

        if ($question === '' || count($options) < 2) {
            return null;
        }

        $closesAt = null;

        if (! empty($data['closesAt'])) {
            $closesAt = DateTimeHelper::toDateTime($data['closesAt']) ?: null;
        }

        return DB::transaction(static function () use ($topic, $question, $data, $closesAt, $options): int {
            $pollId = ReunionDb::insertGetId(Table::POLLS, [
                'topicId' => $topic->id,
                'question' => $question,
                'multiple' => ! empty($data['multiple']),
                'closesAt' => Query::prepareDateForDb($closesAt),
            ]);

            foreach ($options as $i => $label) {
                ReunionDb::insert(Table::POLL_OPTIONS, ['pollId' => $pollId, 'label' => $label, 'sortOrder' => $i + 1]);
            }

            return $pollId;
        });
    }

    /**
     * The poll on a topic with its results.
     *
     * @return array<string, mixed>|null
     */
    public function forTopic(Topic $topic, ?User $viewer): ?array
    {
        $poll = DB::table(Table::POLLS)->where('topicId', $topic->id)->first();

        if ($poll === null) {
            return null;
        }

        $pollId = (int) $poll->id;
        $options = DB::table(Table::POLL_OPTIONS)->where('pollId', $pollId)->orderBy('sortOrder')->get();
        /** @var array<int|string, int|string> $counts */
        $counts = DB::table(Table::POLL_VOTES)
            ->select(['optionId', DB::raw('COUNT(*) as n')])
            ->where('pollId', $pollId)
            ->groupBy('optionId')
            ->pluck('n', 'optionId')
            ->all();
        $mine = $viewer !== null
            ? array_map('intval', DB::table(Table::POLL_VOTES)->where('pollId', $pollId)->where('userId', $viewer->id)->pluck('optionId')->all())
            : [];
        $voters = (int) DB::table(Table::POLL_VOTES)->where('pollId', $pollId)->distinct()->count('userId');
        $total = array_sum(array_map('intval', $counts));
        $closesAt = $poll->closesAt ? DateTimeHelper::toDateTime($poll->closesAt) : null;
        $closesAt = $closesAt instanceof DateTimeInterface ? $closesAt : null;
        $closed = $closesAt !== null && $closesAt <= new DateTime;

        return [
            'id' => $pollId,
            'question' => (string) $poll->question,
            'multiple' => (bool) $poll->multiple,
            'closesAt' => $closesAt,
            'isClosed' => $closed,
            'voters' => $voters,
            'hasVoted' => $mine !== [],
            'canVote' => ! $closed && $mine === [] && $this->canVote($topic, $viewer),
            'options' => $options->map(static function (object $o) use ($counts, $total, $mine): array {
                $n = (int) ($counts[$o->id] ?? 0);

                return [
                    'id' => (int) $o->id,
                    'label' => (string) $o->label,
                    'votes' => $n,
                    'percent' => $total > 0 ? (int) round($n * 100 / $total) : 0,
                    'mine' => in_array((int) $o->id, $mine, true),
                ];
            })->values()->all(),
        ];
    }

    public function canVote(Topic $topic, ?User $user): bool
    {
        $plugin = Reunion::getInstance();

        return Edition::allowsPolls($plugin->isPro())
            && $user !== null
            && ! $plugin->members->isBanned($user)
            && $topic->getIsLive()
            && $plugin->access->canViewTopic($topic, $user);
    }

    /** @param array<int|string> $optionIds */
    public function vote(Topic $topic, User $user, array $optionIds): bool
    {
        $poll = $this->forTopic($topic, $user);

        if ($poll === null || ! $poll['canVote']) {
            return false;
        }

        $valid = array_column($poll['options'], 'id');
        $optionIds = array_values(array_unique(array_filter(array_map('intval', $optionIds), static fn ($id) => in_array($id, $valid, true))));

        if ($optionIds === [] || (! $poll['multiple'] && count($optionIds) > 1)) {
            return false;
        }

        try {
            return DB::transaction(static function () use ($poll, $user, $optionIds): bool {
                // A single-choice poll re-checks inside the transaction: two tabs voting at once.
                if (! $poll['multiple'] && DB::table(Table::POLL_VOTES)->where('pollId', $poll['id'])->where('userId', $user->id)->exists()) {
                    return false;
                }

                foreach ($optionIds as $optionId) {
                    if (ReunionDb::insertOrIgnore(Table::POLL_VOTES, ['pollId' => $poll['id'], 'optionId' => $optionId, 'userId' => $user->id]) === 0) {
                        // Already voted for it: the whole vote is refused, as one.
                        throw new RuntimeException('duplicate vote');
                    }
                }

                return true;
            });
        } catch (Throwable) {
            return false;
        }
    }
}
