<?php

declare(strict_types=1);

namespace justinholtweb\reunion\migrations;

use craft\db\Migration;
use craft\db\Table as CraftTable;
use justinholtweb\reunion\records\Table;

/**
 * The whole schema.
 *
 * Counters are unsigned and default to zero, and are only ever changed with SQL arithmetic — see
 * {@see \justinholtweb\reunion\services\Counters}. The indexes are the ones the hot paths need: a
 * forum page reads `(forumId, isTrashed, state, stickiness, lastPostAt)`, a topic page reads
 * `(topicId, position)`, the throttle reads `(authorId, postedAt)`.
 */
class Install extends Migration
{
    public function safeUp(): bool
    {
        $this->createTable(Table::FORUMS, [
            'id' => $this->primaryKey(),
            'parentId' => $this->integer(),
            'name' => $this->string()->notNull(),
            'handle' => $this->string(64)->notNull(),
            'slug' => $this->string(128)->notNull(),
            'description' => $this->text(),
            'type' => $this->string(16)->notNull()->defaultValue('forum'),
            'readAccess' => $this->string(16)->notNull()->defaultValue('public'),
            'postAccess' => $this->string(16)->notNull()->defaultValue('members'),
            'isClosed' => $this->boolean()->notNull()->defaultValue(false),
            'isQuestion' => $this->boolean()->notNull()->defaultValue(false),
            'enabled' => $this->boolean()->notNull()->defaultValue(true),
            'sortOrder' => $this->smallInteger()->unsigned()->notNull()->defaultValue(0),
            'topicCount' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'postCount' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'lastPostId' => $this->integer(),
            'lastTopicId' => $this->integer(),
            'lastPostAt' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::FORUMS, ['handle'], true);
        $this->createIndex(null, Table::FORUMS, ['slug'], true);
        $this->createIndex(null, Table::FORUMS, ['parentId', 'sortOrder']);
        $this->addForeignKey(null, Table::FORUMS, ['parentId'], Table::FORUMS, ['id'], 'SET NULL');

        $this->createTable(Table::TOPICS, [
            'id' => $this->integer()->notNull(),
            'forumId' => $this->integer()->notNull(),
            'authorId' => $this->integer(),
            'state' => $this->string(16)->notNull()->defaultValue('live'),
            'isTrashed' => $this->boolean()->notNull()->defaultValue(false),
            'stickiness' => $this->tinyInteger()->unsigned()->notNull()->defaultValue(0),
            'isClosed' => $this->boolean()->notNull()->defaultValue(false),
            'postCount' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'lastPosition' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'lastPostId' => $this->integer(),
            'lastPostAt' => $this->dateTime(),
            'lastPosterId' => $this->integer(),
            'viewCount' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'acceptedPostId' => $this->integer(),
            'mergedIntoId' => $this->integer(),
            'postedAt' => $this->dateTime()->notNull(),
            'PRIMARY KEY([[id]])',
        ]);
        $this->createIndex(null, Table::TOPICS, ['forumId', 'isTrashed', 'state', 'stickiness', 'lastPostAt']);
        $this->createIndex(null, Table::TOPICS, ['forumId', 'lastPostAt']);
        $this->createIndex(null, Table::TOPICS, ['authorId', 'postedAt']);
        $this->createIndex(null, Table::TOPICS, ['lastPostAt']);
        $this->addForeignKey(null, Table::TOPICS, ['id'], CraftTable::ELEMENTS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::TOPICS, ['forumId'], Table::FORUMS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::TOPICS, ['authorId'], CraftTable::USERS, ['id'], 'SET NULL');

        $this->createTable(Table::POSTS, [
            'id' => $this->integer()->notNull(),
            'topicId' => $this->integer()->notNull(),
            'authorId' => $this->integer(),
            'position' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'state' => $this->string(16)->notNull()->defaultValue('live'),
            'isTrashed' => $this->boolean()->notNull()->defaultValue(false),
            'source' => $this->mediumText(),
            'bodyHtml' => $this->mediumText(),
            'purifierVersion' => $this->smallInteger()->unsigned()->notNull()->defaultValue(0),
            'ipHash' => $this->string(64),
            'postedAt' => $this->dateTime()->notNull(),
            'editedAt' => $this->dateTime(),
            'editorId' => $this->integer(),
            'editCount' => $this->smallInteger()->unsigned()->notNull()->defaultValue(0),
            'reactionCount' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'PRIMARY KEY([[id]])',
        ]);
        $this->createIndex(null, Table::POSTS, ['topicId', 'position']);
        $this->createIndex(null, Table::POSTS, ['topicId', 'isTrashed', 'state', 'postedAt']);
        $this->createIndex(null, Table::POSTS, ['authorId', 'postedAt']);
        $this->createIndex(null, Table::POSTS, ['state']);
        $this->addForeignKey(null, Table::POSTS, ['id'], CraftTable::ELEMENTS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::POSTS, ['topicId'], Table::TOPICS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::POSTS, ['authorId'], CraftTable::USERS, ['id'], 'SET NULL');
        $this->addForeignKey(null, Table::POSTS, ['editorId'], CraftTable::USERS, ['id'], 'SET NULL');

        $this->createTable(Table::POST_EDITS, [
            'id' => $this->primaryKey(),
            'postId' => $this->integer()->notNull(),
            'editorId' => $this->integer(),
            'source' => $this->mediumText(),
            'reason' => $this->string(255),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::POST_EDITS, ['postId']);
        $this->addForeignKey(null, Table::POST_EDITS, ['postId'], Table::POSTS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::POST_EDITS, ['editorId'], CraftTable::USERS, ['id'], 'SET NULL');

        $this->createTable(Table::MEMBERS, [
            'id' => $this->integer()->notNull(),
            'postCount' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'topicCount' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'trustLevel' => $this->tinyInteger()->unsigned()->notNull()->defaultValue(0),
            'trustLocked' => $this->boolean()->notNull()->defaultValue(false),
            'signature' => $this->string(500),
            'digest' => $this->string(16),
            'lastDigestAt' => $this->dateTime(),
            'lastPostAt' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'PRIMARY KEY([[id]])',
        ]);
        $this->addForeignKey(null, Table::MEMBERS, ['id'], CraftTable::USERS, ['id'], 'CASCADE');

        $this->createTable(Table::SUBSCRIPTIONS, [
            'id' => $this->primaryKey(),
            'userId' => $this->integer()->notNull(),
            'topicId' => $this->integer(),
            'forumId' => $this->integer(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::SUBSCRIPTIONS, ['userId', 'topicId'], true);
        $this->createIndex(null, Table::SUBSCRIPTIONS, ['userId', 'forumId'], true);
        $this->createIndex(null, Table::SUBSCRIPTIONS, ['topicId']);
        $this->createIndex(null, Table::SUBSCRIPTIONS, ['forumId']);
        $this->addForeignKey(null, Table::SUBSCRIPTIONS, ['userId'], CraftTable::USERS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::SUBSCRIPTIONS, ['topicId'], Table::TOPICS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::SUBSCRIPTIONS, ['forumId'], Table::FORUMS, ['id'], 'CASCADE');

        $this->createTable(Table::FAVOURITES, [
            'id' => $this->primaryKey(),
            'userId' => $this->integer()->notNull(),
            'topicId' => $this->integer()->notNull(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::FAVOURITES, ['userId', 'topicId'], true);
        $this->addForeignKey(null, Table::FAVOURITES, ['userId'], CraftTable::USERS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::FAVOURITES, ['topicId'], Table::TOPICS, ['id'], 'CASCADE');

        $this->createTable(Table::READS, [
            'userId' => $this->integer()->notNull(),
            'topicId' => $this->integer()->notNull(),
            'lastReadPosition' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'dateRead' => $this->dateTime()->notNull(),
            'PRIMARY KEY([[userId]], [[topicId]])',
        ]);
        $this->createIndex(null, Table::READS, ['dateRead']);
        $this->addForeignKey(null, Table::READS, ['userId'], CraftTable::USERS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::READS, ['topicId'], Table::TOPICS, ['id'], 'CASCADE');

        $this->createTable(Table::BANS, [
            'id' => $this->primaryKey(),
            'userId' => $this->integer()->notNull(),
            'reason' => $this->string(255),
            'expiresAt' => $this->dateTime(),
            'bannedById' => $this->integer(),
            // Whether a global moderator placed the ban. Null (unknown) is treated as true.
            'bannedByGlobal' => $this->boolean(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::BANS, ['userId'], true);
        $this->addForeignKey(null, Table::BANS, ['userId'], CraftTable::USERS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::BANS, ['bannedById'], CraftTable::USERS, ['id'], 'SET NULL');

        $this->createTable(Table::REPORTS, [
            'id' => $this->primaryKey(),
            'postId' => $this->integer()->notNull(),
            'reporterId' => $this->integer()->notNull(),
            'reason' => $this->string(32)->notNull()->defaultValue('other'),
            'note' => $this->string(500),
            'status' => $this->string(16)->notNull()->defaultValue('open'),
            'resolvedById' => $this->integer(),
            'resolvedAt' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::REPORTS, ['postId', 'reporterId'], true);
        $this->createIndex(null, Table::REPORTS, ['status', 'dateCreated']);
        $this->addForeignKey(null, Table::REPORTS, ['postId'], Table::POSTS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::REPORTS, ['reporterId'], CraftTable::USERS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::REPORTS, ['resolvedById'], CraftTable::USERS, ['id'], 'SET NULL');

        $this->createTable(Table::REACTIONS, [
            'id' => $this->primaryKey(),
            'postId' => $this->integer()->notNull(),
            'userId' => $this->integer()->notNull(),
            'reaction' => $this->string(32)->notNull(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::REACTIONS, ['postId', 'userId', 'reaction'], true);
        $this->addForeignKey(null, Table::REACTIONS, ['postId'], Table::POSTS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::REACTIONS, ['userId'], CraftTable::USERS, ['id'], 'CASCADE');

        $this->createTable(Table::POLLS, [
            'id' => $this->primaryKey(),
            'topicId' => $this->integer()->notNull(),
            'question' => $this->string(255)->notNull(),
            'multiple' => $this->boolean()->notNull()->defaultValue(false),
            'closesAt' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::POLLS, ['topicId'], true);
        $this->addForeignKey(null, Table::POLLS, ['topicId'], Table::TOPICS, ['id'], 'CASCADE');

        $this->createTable(Table::POLL_OPTIONS, [
            'id' => $this->primaryKey(),
            'pollId' => $this->integer()->notNull(),
            'label' => $this->string(255)->notNull(),
            'sortOrder' => $this->smallInteger()->unsigned()->notNull()->defaultValue(0),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::POLL_OPTIONS, ['pollId', 'sortOrder']);
        $this->addForeignKey(null, Table::POLL_OPTIONS, ['pollId'], Table::POLLS, ['id'], 'CASCADE');

        $this->createTable(Table::POLL_VOTES, [
            'id' => $this->primaryKey(),
            'pollId' => $this->integer()->notNull(),
            'optionId' => $this->integer()->notNull(),
            'userId' => $this->integer()->notNull(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::POLL_VOTES, ['optionId', 'userId'], true);
        $this->createIndex(null, Table::POLL_VOTES, ['pollId', 'userId']);
        $this->addForeignKey(null, Table::POLL_VOTES, ['pollId'], Table::POLLS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::POLL_VOTES, ['optionId'], Table::POLL_OPTIONS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::POLL_VOTES, ['userId'], CraftTable::USERS, ['id'], 'CASCADE');

        $this->createTable(Table::ATTACHMENTS, [
            'id' => $this->primaryKey(),
            'postId' => $this->integer()->notNull(),
            'assetId' => $this->integer()->notNull(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::ATTACHMENTS, ['postId', 'assetId'], true);
        $this->addForeignKey(null, Table::ATTACHMENTS, ['postId'], Table::POSTS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::ATTACHMENTS, ['assetId'], CraftTable::ASSETS, ['id'], 'CASCADE');

        return true;
    }

    public function safeDown(): bool
    {
        // Element rows first, so the topics and posts do not survive as orphans in `elements`.
        foreach ([Table::POSTS, Table::TOPICS] as $table) {
            if ($this->db->tableExists($table)) {
                $ids = (new \craft\db\Query())->select('id')->from($table)->column();
                foreach (array_chunk($ids, 500) as $chunk) {
                    $this->delete(CraftTable::ELEMENTS, ['id' => $chunk]);
                }
            }
        }

        foreach ([
            Table::ATTACHMENTS, Table::POLL_VOTES, Table::POLL_OPTIONS, Table::POLLS, Table::REACTIONS,
            Table::REPORTS, Table::BANS, Table::READS, Table::FAVOURITES, Table::SUBSCRIPTIONS,
            Table::MEMBERS, Table::POST_EDITS, Table::POSTS, Table::TOPICS, Table::FORUMS,
        ] as $table) {
            $this->dropTableIfExists($table);
        }

        return true;
    }
}
