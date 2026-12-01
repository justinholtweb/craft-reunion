<?php

declare(strict_types=1);

namespace justinholtweb\reunion\migrations;

use craft\db\Migration;
use justinholtweb\reunion\records\Table;

/**
 * Record whether a ban was placed by a global moderator, so lifting it does not depend on the
 * placer's account still existing. Existing bans keep NULL, which unban() treats as global.
 */
class m261201_000000_ban_scope extends Migration
{
    public function safeUp(): bool
    {
        if (!$this->db->columnExists(Table::BANS, 'bannedByGlobal')) {
            $this->addColumn(Table::BANS, 'bannedByGlobal', (string)$this->boolean()->after('bannedById'));
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261201_000000_ban_scope cannot be reverted.\n";

        return false;
    }
}
