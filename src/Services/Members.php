<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Services;

use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use DateTime;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\Reunion\Models\Edition;
use JustinHoltWeb\Reunion\Reunion;
use JustinHoltWeb\Reunion\Support\Db as ReunionDb;
use JustinHoltWeb\Reunion\Support\Table;
use RuntimeException;

use function CraftCms\Cms\t;

/**
 * Members are Craft users. This is what the forum adds to one: counts, a trust level, a
 * signature, a digest preference, and whether they are banned.
 *
 * Bans are rows rather than a user group or a permission, so a moderator can ban someone without
 * being allowed to edit users, and so a ban can expire. Admins cannot be banned — an admin can
 * undo any ban anyway, and "I banned the owner" is not a state worth supporting.
 *
 * The count columns on `reunion_members` belong to {@see Counters}; this class writes only the
 * member's own settings (trust, signature, digest) and bans.
 */
class Members
{
    public const string DIGEST_DAILY = 'daily';

    public const string DIGEST_WEEKLY = 'weekly';

    /** @var array<int, bool> */
    private array $banned = [];

    /** @var array<int, array<string, mixed>> */
    private array $rows = [];

    public function reset(): void
    {
        $this->banned = [];
        $this->rows = [];
    }

    /** @return array<string, mixed> */
    public function getRow(int $userId): array
    {
        if (! isset($this->rows[$userId])) {
            $row = DB::table(Table::MEMBERS)->where('id', $userId)->first();
            $this->rows[$userId] = $row !== null ? (array) $row : [
                'id' => $userId, 'postCount' => 0, 'topicCount' => 0, 'trustLevel' => 0, 'trustLocked' => 0,
                'signature' => null, 'digest' => null, 'lastPostAt' => null, 'lastDigestAt' => null,
            ];
        }

        return $this->rows[$userId];
    }

    /**
     * Rows for many users at once, for a topic page.
     *
     * @param  array<int|string|null>  $userIds
     * @return array<int, array<string, mixed>>
     */
    public function preload(array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        $missing = array_values(array_diff($userIds, array_keys($this->rows)));

        if ($missing !== []) {
            foreach (DB::table(Table::MEMBERS)->whereIn('id', $missing)->get() as $row) {
                $this->rows[(int) $row->id] = (array) $row;
            }

            foreach ($missing as $id) {
                $this->getRow($id);
            }
        }

        return array_intersect_key($this->rows, array_flip($userIds));
    }

    public function postCount(User $user): int
    {
        return (int) $this->getRow((int) $user->id)['postCount'];
    }

    // Bans
    // -------------------------------------------------------------------------

    public function isBanned(?User $user): bool
    {
        if ($user === null || $user->admin) {
            return false;
        }

        $id = (int) $user->id;

        if (! isset($this->banned[$id])) {
            $row = DB::table(Table::BANS)->where('userId', $id)->first();
            $this->banned[$id] = $row !== null
                && ($row->expiresAt === null || $this->toDate($row->expiresAt) > new DateTime);
        }

        return $this->banned[$id];
    }

    /** @return array<string, mixed>|null */
    public function getBan(User $user): ?array
    {
        $row = DB::table(Table::BANS)->where('userId', $user->id)->first();

        return $row !== null ? (array) $row : null;
    }

    public function ban(User $user, ?User $by, ?string $reason = null, ?DateTime $until = null): void
    {
        if ($user->admin) {
            throw new RuntimeException(t('Admins cannot be banned.', category: 'reunion'));
        }

        // Recorded now, not looked up later: the placer's account may be gone by the time anyone
        // asks. A ban placed with no user (a console command, a script) counts as global.
        $global = $by === null || Reunion::getInstance()->access->canModerateEverywhere($by);
        $columns = [
            'reason' => $reason !== null ? mb_substr($reason, 0, 255) : null,
            'expiresAt' => Query::prepareDateForDb($until),
            'bannedById' => $by?->id,
            'bannedByGlobal' => $global,
        ];

        // A re-ban never lowers the scope: a forum moderator re-banning someone a global moderator
        // banned must not turn it into a ban they could then lift themselves. The scope and the
        // placer are only replaced by a global ban, and the later of the two expiries is kept.
        $update = $columns;

        if (! $global) {
            unset($update['bannedByGlobal'], $update['bannedById']);
        }

        $existing = $this->getBan($user);

        if ($existing !== null && ($existing['expiresAt'] === null || ($until !== null && $this->toDate($existing['expiresAt']) > $until))) {
            unset($update['expiresAt']);
        }

        $update['dateUpdated'] = ReunionDb::now();

        DB::table(Table::BANS)->upsert(
            [ReunionDb::stamp(Table::BANS, ['userId' => $user->id] + $columns)],
            ['userId'],
            $update,
        );

        unset($this->banned[(int) $user->id]);
    }

    public function unban(User $user): void
    {
        DB::table(Table::BANS)->where('userId', $user->id)->delete();
        unset($this->banned[(int) $user->id]);
    }

    /** @return list<array<string, mixed>> */
    public function getBans(): array
    {
        return DB::table(Table::BANS)->orderByDesc('dateCreated')->get()->map(static fn ($row) => (array) $row)->values()->all();
    }

    public function pruneExpiredBans(): int
    {
        return DB::table(Table::BANS)
            ->whereNotNull('expiresAt')
            ->where('expiresAt', '<', Query::prepareDateForDb(new DateTime))
            ->delete();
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

        $plugin = Reunion::getInstance();

        if (! Edition::allowsTrustLevels($plugin->isPro()) || ! $plugin->getSettings()->trustEnabled) {
            return 1;
        }

        return (int) $this->getRow((int) $user->id)['trustLevel'];
    }

    /** What level the numbers say, ignoring a manual lock. */
    public function computeTrustLevel(User $user): int
    {
        $settings = Reunion::getInstance()->getSettings();
        $posts = $this->postCount($user);
        $days = $user->dateCreated ? (int) floor((time() - $user->dateCreated->getTimestamp()) / 86400) : 0;
        $upheld = DB::table(Table::REPORTS.' as r')
            ->join(Table::POSTS.' as p', 'p.id', '=', 'r.postId')
            ->where('p.authorId', $user->id)
            ->where('r.status', 'upheld')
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
        if (! Edition::allowsTrustLevels(Reunion::getInstance()->isPro())) {
            return 1;
        }

        $row = $this->getRow((int) $user->id);

        if ((bool) $row['trustLocked']) {
            return (int) $row['trustLevel'];
        }

        $level = $this->computeTrustLevel($user);

        if ($level !== (int) $row['trustLevel']) {
            $this->upsertMember((int) $user->id, ['trustLevel' => $level]);
        }

        return $level;
    }

    /** A moderator's override. `null` releases the lock and recomputes. */
    public function setTrustLevel(User $user, ?int $level): void
    {
        if ($level === null) {
            $this->upsertMember((int) $user->id, ['trustLocked' => false]);
            $this->refreshTrust($user);

            return;
        }

        $level = max(0, min(3, $level));
        $this->upsertMember((int) $user->id, ['trustLevel' => $level, 'trustLocked' => true]);
    }

    /** Few enough live posts that the new-member link cap applies. */
    public function isNew(User $user): bool
    {
        if ($user->admin) {
            return false;
        }

        $plugin = Reunion::getInstance();

        if (Edition::allowsTrustLevels($plugin->isPro()) && $plugin->getSettings()->trustEnabled) {
            return $this->trustLevel($user) < 2;
        }

        return $this->postCount($user) < $plugin->getSettings()->newMemberPostThreshold;
    }

    // Preferences
    // -------------------------------------------------------------------------

    public function savePreferences(User $user, ?string $signature, ?string $digest): void
    {
        $signature = $signature !== null ? mb_substr(trim(strip_tags($signature)), 0, 500) : null;

        if (! in_array($digest, [null, self::DIGEST_DAILY, self::DIGEST_WEEKLY], true)) {
            $digest = null;
        }

        $this->upsertMember((int) $user->id, ['signature' => $signature ?: null, 'digest' => $digest]);
    }

    /** The member's digest choice, or null when they get immediate email (always null on Lite). */
    public function digestFor(int $userId): ?string
    {
        if (! Edition::allowsDigests(Reunion::getInstance()->isPro())) {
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
        $base = Reunion::getInstance()->getSettings()->getForumPath();

        return $base === '' ? null : Url::siteUrl($base.'/u/'.rawurlencode((string) $user->username));
    }

    // Internals
    // -------------------------------------------------------------------------

    /**
     * Insert the member's row with these columns, or update just these columns on the existing
     * one. Never touches the count columns, which {@see Counters} owns.
     *
     * @param  array<string, mixed>  $columns
     */
    private function upsertMember(int $userId, array $columns): void
    {
        DB::table(Table::MEMBERS)->upsert(
            [ReunionDb::stamp(Table::MEMBERS, ['id' => $userId] + $columns)],
            ['id'],
            $columns + ['dateUpdated' => ReunionDb::now()],
        );

        unset($this->rows[$userId]);
    }

    private function toDate(mixed $value): DateTimeInterface
    {
        $date = DateTimeHelper::toDateTime($value);

        return $date !== false ? $date : new DateTime('@0');
    }
}
