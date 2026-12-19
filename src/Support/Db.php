<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Support;

use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Str;
use Illuminate\Support\Facades\DB as LaravelDb;

/**
 * Craft 5's `Db::insert()` filled in `dateCreated`, `dateUpdated` and `uid`; Laravel's builder
 * doesn't. Every insert into a table that has those columns goes through here, so none of them
 * is ever left to a NOT NULL error (or, on SQLite, silently empty).
 */
final class Db
{
    /** Tables with dateCreated, dateUpdated and uid. */
    private const array STAMPED = [
        Table::FORUMS, Table::POST_EDITS, Table::SUBSCRIPTIONS, Table::FAVOURITES, Table::BANS,
        Table::REPORTS, Table::REACTIONS, Table::POLLS, Table::POLL_OPTIONS, Table::POLL_VOTES,
        Table::ATTACHMENTS,
    ];

    /** Tables with dateCreated and dateUpdated but no uid. */
    private const array DATED = [Table::MEMBERS];

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function stamp(string $table, array $row): array
    {
        if (! in_array($table, self::STAMPED, true) && ! in_array($table, self::DATED, true)) {
            return $row;
        }

        $now = Query::prepareDateForDb(now());
        $row['dateCreated'] ??= $now;
        $row['dateUpdated'] ??= $now;

        if (in_array($table, self::STAMPED, true)) {
            $row['uid'] ??= (string) Str::uuid();
        }

        return $row;
    }

    /** @param array<string, mixed> $row */
    public static function insert(string $table, array $row): bool
    {
        return LaravelDb::table($table)->insert(self::stamp($table, $row));
    }

    /** @param array<string, mixed> $row */
    public static function insertGetId(string $table, array $row): int
    {
        return (int) LaravelDb::table($table)->insertGetId(self::stamp($table, $row));
    }

    /**
     * Insert, ignoring a duplicate of a unique index — the "favourite it twice, once counts" case.
     *
     * @param  array<string, mixed>  $row
     * @return int rows inserted (0 when it already existed)
     */
    public static function insertOrIgnore(string $table, array $row): int
    {
        return LaravelDb::table($table)->insertOrIgnore(self::stamp($table, $row));
    }

    public static function now(): string
    {
        return (string) Query::prepareDateForDb(now());
    }
}
