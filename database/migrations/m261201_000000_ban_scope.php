<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use JustinHoltWeb\Reunion\Support\Table;

/**
 * Reunion 5's last migration, kept under its Craft 5 name so a site that ran it there sees it as
 * applied. Records whether a ban was placed by a global moderator, so lifting it doesn't depend
 * on the placer's account still existing. Existing bans keep NULL, which unban() treats as global.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable(Table::BANS) && ! Schema::hasColumn(Table::BANS, 'bannedByGlobal')) {
            Schema::table(Table::BANS, function (Blueprint $t) {
                $t->boolean('bannedByGlobal')->nullable()->after('bannedById');
            });
        }
    }

    public function down(): void {}
};
