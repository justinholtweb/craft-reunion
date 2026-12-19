<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Database\Migrations;

use CraftCms\Cms\Database\Migration;
use CraftCms\Cms\Database\Table as CraftTable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JustinHoltWeb\Reunion\Elements\Post;
use JustinHoltWeb\Reunion\Elements\Topic;
use JustinHoltWeb\Reunion\Services\Counters;
use JustinHoltWeb\Reunion\Support\Table;

/**
 * The whole schema, as Reunion 5.0.0 left it.
 *
 * A site upgrading from Reunion 5 already has every table (that is what `$minVersionRequired`
 * guarantees), so nothing is created twice.
 *
 * Counters are unsigned and default to zero, and are only ever changed with SQL arithmetic — see
 * {@see Counters}. The indexes are the ones the hot paths need: a
 * forum page reads `(forumId, isTrashed, state, stickiness, lastPostAt)`, a topic page reads
 * `(topicId, position)`, the throttle reads `(authorId, postedAt)`.
 */
class Install extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable(Table::FORUMS)) {
            return;
        }

        Schema::create(Table::FORUMS, function (Blueprint $t) {
            $t->integer('id', true);
            $t->integer('parentId')->nullable();
            $t->string('name');
            $t->string('handle', 64);
            $t->string('slug', 128);
            $t->text('description')->nullable();
            $t->string('type', 16)->default('forum');
            $t->string('readAccess', 16)->default('public');
            $t->string('postAccess', 16)->default('members');
            $t->boolean('isClosed')->default(false);
            $t->boolean('isQuestion')->default(false);
            $t->boolean('enabled')->default(true);
            $t->smallInteger('sortOrder')->unsigned()->default(0);
            $t->integer('topicCount')->unsigned()->default(0);
            $t->integer('postCount')->unsigned()->default(0);
            $t->integer('lastPostId')->nullable();
            $t->integer('lastTopicId')->nullable();
            $t->dateTime('lastPostAt')->nullable();
            $t->dateTime('dateCreated');
            $t->dateTime('dateUpdated');
            $t->char('uid', 36)->default('0');
            $t->unique(['handle']);
            $t->unique(['slug']);
            $t->index(['parentId', 'sortOrder']);
            $t->foreign('parentId')->references('id')->on(Table::FORUMS)->nullOnDelete();
        });

        Schema::create(Table::TOPICS, function (Blueprint $t) {
            $t->integer('id')->primary();
            $t->integer('forumId');
            $t->integer('authorId')->nullable();
            $t->string('state', 16)->default('live');
            $t->boolean('isTrashed')->default(false);
            $t->tinyInteger('stickiness')->unsigned()->default(0);
            $t->boolean('isClosed')->default(false);
            $t->integer('postCount')->unsigned()->default(0);
            $t->integer('lastPosition')->unsigned()->default(0);
            $t->integer('lastPostId')->nullable();
            $t->dateTime('lastPostAt')->nullable();
            $t->integer('lastPosterId')->nullable();
            $t->integer('viewCount')->unsigned()->default(0);
            $t->integer('acceptedPostId')->nullable();
            $t->integer('mergedIntoId')->nullable();
            $t->dateTime('postedAt');
            // Named: the generated name is past MySQL's 64-character limit.
            $t->index(['forumId', 'isTrashed', 'state', 'stickiness', 'lastPostAt'], 'reunion_topics_forum_page_idx');
            $t->index(['forumId', 'lastPostAt']);
            $t->index(['authorId', 'postedAt']);
            $t->index(['lastPostAt']);
            $t->foreign('id')->references('id')->on(CraftTable::ELEMENTS)->cascadeOnDelete();
            $t->foreign('forumId')->references('id')->on(Table::FORUMS)->cascadeOnDelete();
            $t->foreign('authorId')->references('id')->on(CraftTable::USERS)->nullOnDelete();
        });

        Schema::create(Table::POSTS, function (Blueprint $t) {
            $t->integer('id')->primary();
            $t->integer('topicId');
            $t->integer('authorId')->nullable();
            $t->integer('position')->unsigned()->default(0);
            $t->string('state', 16)->default('live');
            $t->boolean('isTrashed')->default(false);
            $t->mediumText('source')->nullable();
            $t->mediumText('bodyHtml')->nullable();
            $t->smallInteger('purifierVersion')->unsigned()->default(0);
            $t->string('ipHash', 64)->nullable();
            $t->dateTime('postedAt');
            $t->dateTime('editedAt')->nullable();
            $t->integer('editorId')->nullable();
            $t->smallInteger('editCount')->unsigned()->default(0);
            $t->integer('reactionCount')->unsigned()->default(0);
            $t->index(['topicId', 'position']);
            $t->index(['topicId', 'isTrashed', 'state', 'postedAt']);
            $t->index(['authorId', 'postedAt']);
            $t->index(['state']);
            $t->foreign('id')->references('id')->on(CraftTable::ELEMENTS)->cascadeOnDelete();
            $t->foreign('topicId')->references('id')->on(Table::TOPICS)->cascadeOnDelete();
            $t->foreign('authorId')->references('id')->on(CraftTable::USERS)->nullOnDelete();
            $t->foreign('editorId')->references('id')->on(CraftTable::USERS)->nullOnDelete();
        });

        Schema::create(Table::POST_EDITS, function (Blueprint $t) {
            $t->integer('id', true);
            $t->integer('postId');
            $t->integer('editorId')->nullable();
            $t->mediumText('source')->nullable();
            $t->string('reason', 255)->nullable();
            $this->stamps($t);
            $t->index(['postId']);
            $t->foreign('postId')->references('id')->on(Table::POSTS)->cascadeOnDelete();
            $t->foreign('editorId')->references('id')->on(CraftTable::USERS)->nullOnDelete();
        });

        Schema::create(Table::MEMBERS, function (Blueprint $t) {
            $t->integer('id')->primary();
            $t->integer('postCount')->unsigned()->default(0);
            $t->integer('topicCount')->unsigned()->default(0);
            $t->tinyInteger('trustLevel')->unsigned()->default(0);
            $t->boolean('trustLocked')->default(false);
            $t->string('signature', 500)->nullable();
            $t->string('digest', 16)->nullable();
            $t->dateTime('lastDigestAt')->nullable();
            $t->dateTime('lastPostAt')->nullable();
            $t->dateTime('dateCreated');
            $t->dateTime('dateUpdated');
            $t->foreign('id')->references('id')->on(CraftTable::USERS)->cascadeOnDelete();
        });

        Schema::create(Table::SUBSCRIPTIONS, function (Blueprint $t) {
            $t->integer('id', true);
            $t->integer('userId');
            $t->integer('topicId')->nullable();
            $t->integer('forumId')->nullable();
            $this->stamps($t);
            $t->unique(['userId', 'topicId']);
            $t->unique(['userId', 'forumId']);
            $t->index(['topicId']);
            $t->index(['forumId']);
            $t->foreign('userId')->references('id')->on(CraftTable::USERS)->cascadeOnDelete();
            $t->foreign('topicId')->references('id')->on(Table::TOPICS)->cascadeOnDelete();
            $t->foreign('forumId')->references('id')->on(Table::FORUMS)->cascadeOnDelete();
        });

        Schema::create(Table::FAVOURITES, function (Blueprint $t) {
            $t->integer('id', true);
            $t->integer('userId');
            $t->integer('topicId');
            $this->stamps($t);
            $t->unique(['userId', 'topicId']);
            $t->foreign('userId')->references('id')->on(CraftTable::USERS)->cascadeOnDelete();
            $t->foreign('topicId')->references('id')->on(Table::TOPICS)->cascadeOnDelete();
        });

        Schema::create(Table::READS, function (Blueprint $t) {
            $t->integer('userId');
            $t->integer('topicId');
            $t->integer('lastReadPosition')->unsigned()->default(0);
            $t->dateTime('dateRead');
            $t->primary(['userId', 'topicId']);
            $t->index(['dateRead']);
            $t->foreign('userId')->references('id')->on(CraftTable::USERS)->cascadeOnDelete();
            $t->foreign('topicId')->references('id')->on(Table::TOPICS)->cascadeOnDelete();
        });

        Schema::create(Table::BANS, function (Blueprint $t) {
            $t->integer('id', true);
            $t->integer('userId');
            $t->string('reason', 255)->nullable();
            $t->dateTime('expiresAt')->nullable();
            $t->integer('bannedById')->nullable();
            // Whether a global moderator placed the ban. Null (unknown) is treated as true.
            $t->boolean('bannedByGlobal')->nullable();
            $this->stamps($t);
            $t->unique(['userId']);
            $t->foreign('userId')->references('id')->on(CraftTable::USERS)->cascadeOnDelete();
            $t->foreign('bannedById')->references('id')->on(CraftTable::USERS)->nullOnDelete();
        });

        Schema::create(Table::REPORTS, function (Blueprint $t) {
            $t->integer('id', true);
            $t->integer('postId');
            $t->integer('reporterId');
            $t->string('reason', 32)->default('other');
            $t->string('note', 500)->nullable();
            $t->string('status', 16)->default('open');
            $t->integer('resolvedById')->nullable();
            $t->dateTime('resolvedAt')->nullable();
            $this->stamps($t);
            $t->unique(['postId', 'reporterId']);
            $t->index(['status', 'dateCreated']);
            $t->foreign('postId')->references('id')->on(Table::POSTS)->cascadeOnDelete();
            $t->foreign('reporterId')->references('id')->on(CraftTable::USERS)->cascadeOnDelete();
            $t->foreign('resolvedById')->references('id')->on(CraftTable::USERS)->nullOnDelete();
        });

        Schema::create(Table::REACTIONS, function (Blueprint $t) {
            $t->integer('id', true);
            $t->integer('postId');
            $t->integer('userId');
            $t->string('reaction', 32);
            $this->stamps($t);
            $t->unique(['postId', 'userId', 'reaction']);
            $t->foreign('postId')->references('id')->on(Table::POSTS)->cascadeOnDelete();
            $t->foreign('userId')->references('id')->on(CraftTable::USERS)->cascadeOnDelete();
        });

        Schema::create(Table::POLLS, function (Blueprint $t) {
            $t->integer('id', true);
            $t->integer('topicId');
            $t->string('question', 255);
            $t->boolean('multiple')->default(false);
            $t->dateTime('closesAt')->nullable();
            $this->stamps($t);
            $t->unique(['topicId']);
            $t->foreign('topicId')->references('id')->on(Table::TOPICS)->cascadeOnDelete();
        });

        Schema::create(Table::POLL_OPTIONS, function (Blueprint $t) {
            $t->integer('id', true);
            $t->integer('pollId');
            $t->string('label', 255);
            $t->smallInteger('sortOrder')->unsigned()->default(0);
            $this->stamps($t);
            $t->index(['pollId', 'sortOrder']);
            $t->foreign('pollId')->references('id')->on(Table::POLLS)->cascadeOnDelete();
        });

        Schema::create(Table::POLL_VOTES, function (Blueprint $t) {
            $t->integer('id', true);
            $t->integer('pollId');
            $t->integer('optionId');
            $t->integer('userId');
            $this->stamps($t);
            $t->unique(['optionId', 'userId']);
            $t->index(['pollId', 'userId']);
            $t->foreign('pollId')->references('id')->on(Table::POLLS)->cascadeOnDelete();
            $t->foreign('optionId')->references('id')->on(Table::POLL_OPTIONS)->cascadeOnDelete();
            $t->foreign('userId')->references('id')->on(CraftTable::USERS)->cascadeOnDelete();
        });

        Schema::create(Table::ATTACHMENTS, function (Blueprint $t) {
            $t->integer('id', true);
            $t->integer('postId');
            $t->integer('assetId');
            $this->stamps($t);
            $t->unique(['postId', 'assetId']);
            $t->foreign('postId')->references('id')->on(Table::POSTS)->cascadeOnDelete();
            $t->foreign('assetId')->references('id')->on(CraftTable::ASSETS)->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        // Element rows first, so topics and posts don't survive as orphans in `elements`. That
        // cascades to elements_sites and our own topic and post rows; the search index has no
        // foreign key, so it's cleared by hand.
        foreach ([Post::class, Topic::class] as $type) {
            DB::table(CraftTable::ELEMENTS)->where('type', $type)->orderBy('id')->select('id')
                ->chunkById(500, function ($rows): void {
                    $ids = $rows->pluck('id')->all();
                    DB::table(CraftTable::SEARCHINDEX)->whereIn('elementId', $ids)->delete();
                    DB::table(CraftTable::ELEMENTS)->whereIn('id', $ids)->delete();
                });
        }

        foreach ([
            Table::ATTACHMENTS, Table::POLL_VOTES, Table::POLL_OPTIONS, Table::POLLS, Table::REACTIONS,
            Table::REPORTS, Table::BANS, Table::READS, Table::FAVOURITES, Table::SUBSCRIPTIONS,
            Table::MEMBERS, Table::POST_EDITS, Table::POSTS, Table::TOPICS, Table::FORUMS,
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function stamps(Blueprint $t): void
    {
        $t->dateTime('dateCreated');
        $t->dateTime('dateUpdated');
        $t->char('uid', 36)->default('0');
    }
}
