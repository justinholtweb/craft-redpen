<?php

namespace justinholtweb\redpen\migrations;

use craft\db\Migration;

/**
 * Adds the live term-list table to existing installs.
 */
class m261216_000000_term_lists extends Migration
{
    public function safeUp(): bool
    {
        Install::createTermListsTable($this);

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(Install::TABLE_TERM_LISTS);

        return true;
    }
}
