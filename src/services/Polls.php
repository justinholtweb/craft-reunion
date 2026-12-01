<?php

declare(strict_types=1);

namespace justinholtweb\reunion\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use DateTime;
use justinholtweb\reunion\elements\Topic;
use justinholtweb\reunion\models\Edition;
use justinholtweb\reunion\Plugin;
use justinholtweb\reunion\records\Table;
use yii\db\IntegrityException;

/**
 * Polls (Pro): one per topic, made with the topic, single or multiple choice, optionally closing.
 *
 * Votes are rows with a unique `(optionId, userId)`, and single-choice polls refuse a second vote
 * in the same poll. Results are counted at render time — a poll has a handful of options and the
 * `(pollId, userId)` index makes it cheap — so there is no tally to drift.
 */
class Polls extends Component
{
    public const MAX_OPTIONS = 10;

    /** @param array<string, mixed> $data question, options (array or newline list), multiple, closesAt */
    public function createForTopic(User $user, Topic $topic, array $data): ?int
    {
        if (!Edition::allowsPolls(Plugin::getInstance()->isPro()) || $topic->authorId !== (int)$user->id) {
            return null;
        }

        $question = mb_substr(trim(strip_tags((string)($data['question'] ?? ''))), 0, 255);
        $options = $data['options'] ?? [];

        if (is_string($options)) {
            $options = preg_split('/\R/', $options) ?: [];
        }

        $options = array_values(array_unique(array_filter(array_map(
            static fn($o) => mb_substr(trim(strip_tags((string)$o)), 0, 255),
            (array)$options,
        ), static fn($o) => $o !== '')));
        $options = array_slice($options, 0, self::MAX_OPTIONS);

        if ($question === '' || count($options) < 2) {
            return null;
        }

        $closesAt = null;

        if (!empty($data['closesAt'])) {
            $closesAt = DateTimeHelper::toDateTime($data['closesAt']) ?: null;
        }

        Db::insert(Table::POLLS, [
            'topicId' => $topic->id,
            'question' => $question,
            'multiple' => !empty($data['multiple']),
            'closesAt' => Db::prepareDateForDb($closesAt),
        ]);
        $pollId = (int)Craft::$app->getDb()->getLastInsertID(Table::POLLS);

        foreach ($options as $i => $label) {
            Db::insert(Table::POLL_OPTIONS, ['pollId' => $pollId, 'label' => $label, 'sortOrder' => $i + 1]);
        }

        return $pollId;
    }

    /**
     * The poll on a topic with its results.
     *
     * @return array<string, mixed>|null
     */
    public function forTopic(Topic $topic, ?User $viewer): ?array
    {
        $poll = (new Query())->from(Table::POLLS)->where(['topicId' => $topic->id])->one();

        if (!is_array($poll)) {
            return null;
        }

        $options = (new Query())->from(Table::POLL_OPTIONS)->where(['pollId' => $poll['id']])->orderBy(['sortOrder' => SORT_ASC])->all();
        $counts = (new Query())->select(['optionId', 'n' => 'COUNT(*)'])->from(Table::POLL_VOTES)->where(['pollId' => $poll['id']])->groupBy(['optionId'])->pairs();
        $mine = $viewer !== null
            ? array_map('intval', (new Query())->select(['optionId'])->from(Table::POLL_VOTES)->where(['pollId' => $poll['id'], 'userId' => $viewer->id])->column())
            : [];
        $voters = (int)(new Query())->from(Table::POLL_VOTES)->where(['pollId' => $poll['id']])->count('DISTINCT [[userId]]');
        $total = array_sum(array_map('intval', $counts));
        $closesAt = $poll['closesAt'] ? DateTimeHelper::toDateTime($poll['closesAt']) : null;
        $closed = $closesAt !== null && $closesAt <= new DateTime();

        return [
            'id' => (int)$poll['id'],
            'question' => (string)$poll['question'],
            'multiple' => (bool)$poll['multiple'],
            'closesAt' => $closesAt,
            'isClosed' => $closed,
            'voters' => $voters,
            'hasVoted' => $mine !== [],
            'canVote' => !$closed && $mine === [] && $this->canVote($topic, $viewer),
            'options' => array_map(static function(array $o) use ($counts, $total, $mine) {
                $n = (int)($counts[$o['id']] ?? 0);

                return [
                    'id' => (int)$o['id'],
                    'label' => (string)$o['label'],
                    'votes' => $n,
                    'percent' => $total > 0 ? (int)round($n * 100 / $total) : 0,
                    'mine' => in_array((int)$o['id'], $mine, true),
                ];
            }, $options),
        ];
    }

    public function canVote(Topic $topic, ?User $user): bool
    {
        $plugin = Plugin::getInstance();

        return Edition::allowsPolls($plugin->isPro())
            && $user !== null
            && !$plugin->members->isBanned($user)
            && $topic->getIsLive()
            && $plugin->access->canViewTopic($topic, $user);
    }

    /** @param int[] $optionIds */
    public function vote(Topic $topic, User $user, array $optionIds): bool
    {
        $poll = $this->forTopic($topic, $user);

        if ($poll === null || !$poll['canVote']) {
            return false;
        }

        $valid = array_column($poll['options'], 'id');
        $optionIds = array_values(array_unique(array_filter(array_map('intval', $optionIds), static fn($id) => in_array($id, $valid, true))));

        if ($optionIds === [] || (!$poll['multiple'] && count($optionIds) > 1)) {
            return false;
        }

        $transaction = Craft::$app->getDb()->beginTransaction();

        try {
            // A single-choice poll re-checks inside the transaction: two tabs voting at once.
            if (!$poll['multiple'] && (new Query())->from(Table::POLL_VOTES)->where(['pollId' => $poll['id'], 'userId' => $user->id])->exists()) {
                $transaction->rollBack();

                return false;
            }

            foreach ($optionIds as $optionId) {
                Db::insert(Table::POLL_VOTES, ['pollId' => $poll['id'], 'optionId' => $optionId, 'userId' => $user->id]);
            }

            $transaction->commit();
        } catch (IntegrityException) {
            $transaction->rollBack();

            return false;
        }

        return true;
    }
}
