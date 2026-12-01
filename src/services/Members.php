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
use justinholtweb\reunion\models\Edition;
use justinholtweb\reunion\Plugin;
use justinholtweb\reunion\records\Table;
use RuntimeException;

/**
 * Members are Craft users. This is what the forum adds to one: counts, a trust level, a
 * signature, a digest preference, and whether they are banned.
 *
 * Bans are rows rather than a user group or a permission, so a moderator can ban someone without
 * being allowed to edit users, and so a ban can expire. Admins cannot be banned — an admin can
 * undo any ban anyway, and "I banned the owner" is not a state worth supporting.
 */
class Members extends Component
{
    public const DIGEST_DAILY = 'daily';
    public const DIGEST_WEEKLY = 'weekly';

    /** @var array<int, bool> */
    private array $_banned = [];

    /** @var array<int, array<string, mixed>> */
    private array $_rows = [];

    public function reset(): void
    {
        $this->_banned = [];
        $this->_rows = [];
    }

    /** @return array<string, mixed> */
    public function getRow(int $userId): array
    {
        if (!isset($this->_rows[$userId])) {
            $row = (new Query())->from(Table::MEMBERS)->where(['id' => $userId])->one();
            $this->_rows[$userId] = is_array($row) ? $row : ['id' => $userId, 'postCount' => 0, 'topicCount' => 0, 'trustLevel' => 0, 'trustLocked' => 0, 'signature' => null, 'digest' => null, 'lastPostAt' => null, 'lastDigestAt' => null];
        }

        return $this->_rows[$userId];
    }

    /**
     * Rows for many users at once, for a topic page.
     *
     * @param int[] $userIds
     * @return array<int, array<string, mixed>>
     */
    public function preload(array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        $missing = array_values(array_diff($userIds, array_keys($this->_rows)));

        if ($missing !== []) {
            foreach ((new Query())->from(Table::MEMBERS)->where(['id' => $missing])->all() as $row) {
                $this->_rows[(int)$row['id']] = $row;
            }

            foreach ($missing as $id) {
                $this->getRow($id);
            }
        }

        return array_intersect_key($this->_rows, array_flip($userIds));
    }

    public function postCount(User $user): int
    {
        return (int)$this->getRow((int)$user->id)['postCount'];
    }

    // Bans
    // -------------------------------------------------------------------------

    public function isBanned(?User $user): bool
    {
        if ($user === null || $user->admin) {
            return false;
        }

        $id = (int)$user->id;

        if (!isset($this->_banned[$id])) {
            $row = (new Query())->from(Table::BANS)->where(['userId' => $id])->one();
            $this->_banned[$id] = is_array($row)
                && ($row['expiresAt'] === null || DateTimeHelper::toDateTime($row['expiresAt']) > new DateTime());
        }

        return $this->_banned[$id];
    }

    /** @return array<string, mixed>|null */
    public function getBan(User $user): ?array
    {
        $row = (new Query())->from(Table::BANS)->where(['userId' => $user->id])->one();

        return is_array($row) ? $row : null;
    }

    public function ban(User $user, ?User $by, ?string $reason = null, ?DateTime $until = null): void
    {
        if ($user->admin) {
            throw new RuntimeException(Craft::t('reunion', 'Admins cannot be banned.'));
        }

        // Recorded now, not looked up later: the placer's account may be gone by the time anyone
        // asks. A ban placed with no user (a console command, a script) counts as global.
        $global = $by === null || Plugin::getInstance()->access->canModerateEverywhere($by);
        $columns = [
            'reason' => $reason !== null ? mb_substr($reason, 0, 255) : null,
            'expiresAt' => Db::prepareDateForDb($until),
            'bannedById' => $by?->id,
            'bannedByGlobal' => $global,
        ];

        // A re-ban never lowers the scope: a forum moderator re-banning someone a global moderator
        // banned must not turn it into a ban they could then lift themselves. The scope and the
        // placer are only replaced by a global ban, and the later of the two expiries is kept.
        $update = $columns;

        if (!$global) {
            unset($update['bannedByGlobal'], $update['bannedById']);
        }

        $existing = $this->getBan($user);

        if ($existing !== null && ($existing['expiresAt'] === null || ($until !== null && DateTimeHelper::toDateTime($existing['expiresAt']) > $until))) {
            unset($update['expiresAt']);
        }

        Db::upsert(Table::BANS, ['userId' => $user->id] + $columns, $update);

        unset($this->_banned[(int)$user->id]);
    }

    public function unban(User $user): void
    {
        Db::delete(Table::BANS, ['userId' => $user->id]);
        unset($this->_banned[(int)$user->id]);
    }

    /** @return array<int, array<string, mixed>> */
    public function getBans(): array
    {
        return (new Query())->from(Table::BANS)->orderBy(['dateCreated' => SORT_DESC])->all();
    }

    public function pruneExpiredBans(): int
    {
        return Db::delete(Table::BANS, ['and', ['not', ['expiresAt' => null]], ['<', 'expiresAt', Db::prepareDateForDb(new DateTime())]]);
    }

    // Trust
    // -------------------------------------------------------------------------

    /**
     * The member's trust level, 0–3.
     *
     * On Lite there are no trust levels: everybody is treated as level 1, and the "new member"
     * rules use the simpler post-count threshold instead.
     */
    public function trustLevel(User $user): int
    {
        if ($user->admin) {
            return 3;
        }

        if (!Edition::allowsTrustLevels(Plugin::getInstance()->isPro()) || !Plugin::getInstance()->getSettings()->trustEnabled) {
            return 1;
        }

        return (int)$this->getRow((int)$user->id)['trustLevel'];
    }

    /** What level the numbers say, ignoring a manual lock. */
    public function computeTrustLevel(User $user): int
    {
        $settings = Plugin::getInstance()->getSettings();
        $posts = $this->postCount($user);
        $days = $user->dateCreated ? (int)floor((time() - $user->dateCreated->getTimestamp()) / 86400) : 0;
        $upheld = (int)(new Query())
            ->from(['r' => Table::REPORTS])
            ->innerJoin(['p' => Table::POSTS], '[[p.id]] = [[r.postId]]')
            ->where(['p.authorId' => $user->id, 'r.status' => 'upheld'])
            ->count();

        $level = 0;

        if ($posts >= $settings->trust1Posts && $days >= $settings->trust1Days) {
            $level = 1;
        }

        if ($level === 1 && $posts >= $settings->trust2Posts && $days >= $settings->trust2Days && $upheld === 0) {
            $level = 2;
        }

        if ($level === 2 && $posts >= $settings->trust3Posts && $days >= $settings->trust3Days) {
            $level = 3;
        }

        return $level;
    }

    /** Re-evaluate after a post. Never lowers a locked level, and never raises past what was earned. */
    public function refreshTrust(User $user): int
    {
        if (!Edition::allowsTrustLevels(Plugin::getInstance()->isPro())) {
            return 1;
        }

        $row = $this->getRow((int)$user->id);

        if ((bool)$row['trustLocked']) {
            return (int)$row['trustLevel'];
        }

        $level = $this->computeTrustLevel($user);

        if ($level !== (int)$row['trustLevel']) {
            Db::upsert(Table::MEMBERS, ['id' => $user->id, 'trustLevel' => $level], ['trustLevel' => $level]);
            unset($this->_rows[(int)$user->id]);
        }

        return $level;
    }

    /** A moderator's override. `null` releases the lock and recomputes. */
    public function setTrustLevel(User $user, ?int $level): void
    {
        if ($level === null) {
            Db::upsert(Table::MEMBERS, ['id' => $user->id, 'trustLocked' => false], ['trustLocked' => false]);
            unset($this->_rows[(int)$user->id]);
            $this->refreshTrust($user);

            return;
        }

        $level = max(0, min(3, $level));
        Db::upsert(Table::MEMBERS, ['id' => $user->id, 'trustLevel' => $level, 'trustLocked' => true], ['trustLevel' => $level, 'trustLocked' => true]);
        unset($this->_rows[(int)$user->id]);
    }

    /** Few enough live posts that the new-member link cap applies. */
    public function isNew(User $user): bool
    {
        if ($user->admin) {
            return false;
        }

        if (Edition::allowsTrustLevels(Plugin::getInstance()->isPro()) && Plugin::getInstance()->getSettings()->trustEnabled) {
            return $this->trustLevel($user) < 2;
        }

        return $this->postCount($user) < Plugin::getInstance()->getSettings()->newMemberPostThreshold;
    }

    // Preferences
    // -------------------------------------------------------------------------

    public function savePreferences(User $user, ?string $signature, ?string $digest): void
    {
        $signature = $signature !== null ? mb_substr(trim(strip_tags($signature)), 0, 500) : null;

        if (!in_array($digest, [null, self::DIGEST_DAILY, self::DIGEST_WEEKLY], true)) {
            $digest = null;
        }

        Db::upsert(Table::MEMBERS, ['id' => $user->id, 'signature' => $signature ?: null, 'digest' => $digest], ['signature' => $signature ?: null, 'digest' => $digest]);
        unset($this->_rows[(int)$user->id]);
    }

    /** The member's digest choice, or null when they get immediate email (always null on Lite). */
    public function digestFor(int $userId): ?string
    {
        if (!Edition::allowsDigests(Plugin::getInstance()->isPro())) {
            return null;
        }

        $digest = $this->getRow($userId)['digest'] ?? null;

        return in_array($digest, [self::DIGEST_DAILY, self::DIGEST_WEEKLY], true) ? $digest : null;
    }

    // Profiles
    // -------------------------------------------------------------------------

    public function getUserByUsername(string $username): ?User
    {
        // Active accounts only: no profile page for pending, suspended or locked users.
        $user = User::find()->username($username)->status(User::STATUS_ACTIVE)->one();

        return $user instanceof User ? $user : null;
    }

    public function profileUrl(User $user): ?string
    {
        $base = Plugin::getInstance()->getSettings()->getForumPath();

        return $base === '' ? null : \craft\helpers\UrlHelper::siteUrl($base . '/u/' . rawurlencode((string)$user->username));
    }
}
