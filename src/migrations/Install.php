<?php

namespace justinholtweb\redpen\migrations;

use craft\db\Migration;
use craft\db\Table;

/**
 * Installs RedPen's audit ledger, issue store, dismissal list, sign-off log and live term lists.
 */
class Install extends Migration
{
    public const TABLE_AUDITS = '{{%redpen_audits}}';
    public const TABLE_ISSUES = '{{%redpen_issues}}';
    public const TABLE_IGNORES = '{{%redpen_ignores}}';
    public const TABLE_SIGNOFFS = '{{%redpen_signoffs}}';
    public const TABLE_TERM_LISTS = '{{%redpen_termlists}}';

    public function safeUp(): bool
    {
        $this->createAuditsTable();
        $this->createIssuesTable();
        $this->createIgnoresTable();
        $this->createSignoffsTable();
        self::createTermListsTable($this);

        return true;
    }

    public function safeDown(): bool
    {
        // Child tables first — they carry foreign keys into audits.
        $this->dropTableIfExists(self::TABLE_ISSUES);
        $this->dropTableIfExists(self::TABLE_SIGNOFFS);
        $this->dropTableIfExists(self::TABLE_IGNORES);
        $this->dropTableIfExists(self::TABLE_TERM_LISTS);
        $this->dropTableIfExists(self::TABLE_AUDITS);

        return true;
    }

    /**
     * One row per site-wide scan.
     */
    private function createAuditsTable(): void
    {
        if ($this->db->tableExists(self::TABLE_AUDITS)) {
            return;
        }

        $this->createTable(self::TABLE_AUDITS, [
            'id' => $this->primaryKey(),
            'status' => $this->string(32)->notNull()->defaultValue('pending'),
            'siteId' => $this->integer(),
            'profileHandle' => $this->string(64),
            'config' => $this->text(),
            'elementsChecked' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'fieldsChecked' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'issueCount' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'errorCount' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'warningCount' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'noticeCount' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            // 0-100 content health score, so the dashboard widget can trend it over time.
            'score' => $this->decimal(5, 2),
            'durationMs' => $this->integer()->unsigned(),
            'error' => $this->text(),
            'creatorId' => $this->integer(),
            'dateFinished' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createIndex(null, self::TABLE_AUDITS, ['status']);
        $this->createIndex(null, self::TABLE_AUDITS, ['dateCreated']);

        $this->addForeignKey(null, self::TABLE_AUDITS, ['siteId'], Table::SITES, ['id'], 'CASCADE', null);
        $this->addForeignKey(null, self::TABLE_AUDITS, ['creatorId'], Table::USERS, ['id'], 'SET NULL', null);
    }

    /**
     * Issues found by an audit. Panel checks are transient and never land here.
     */
    private function createIssuesTable(): void
    {
        if ($this->db->tableExists(self::TABLE_ISSUES)) {
            return;
        }

        $this->createTable(self::TABLE_ISSUES, [
            'id' => $this->primaryKey(),
            'auditId' => $this->integer()->notNull(),
            'elementId' => $this->integer(),
            'siteId' => $this->integer(),
            'ruleId' => $this->string(128)->notNull(),
            'category' => $this->string(32)->notNull(),
            'severity' => $this->string(16)->notNull(),
            'fieldHandle' => $this->string(255),
            // Dotted path to a nested value, e.g. `body.3.heading` for a Matrix block field.
            'blockPath' => $this->string(255),
            'message' => $this->text()->notNull(),
            'excerpt' => $this->text(),
            'offset' => $this->integer()->unsigned(),
            'length' => $this->integer()->unsigned(),
            'suggestions' => $this->text(),
            // Hash of the offending text, so a dismissal survives unrelated edits to the field.
            'textHash' => $this->string(40),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createIndex(null, self::TABLE_ISSUES, ['auditId']);
        $this->createIndex(null, self::TABLE_ISSUES, ['elementId', 'siteId']);
        $this->createIndex(null, self::TABLE_ISSUES, ['ruleId']);
        $this->createIndex(null, self::TABLE_ISSUES, ['severity']);

        $this->addForeignKey(null, self::TABLE_ISSUES, ['auditId'], self::TABLE_AUDITS, ['id'], 'CASCADE', null);
        $this->addForeignKey(null, self::TABLE_ISSUES, ['elementId'], Table::ELEMENTS, ['id'], 'CASCADE', null);
        $this->addForeignKey(null, self::TABLE_ISSUES, ['siteId'], Table::SITES, ['id'], 'CASCADE', null);
    }

    /**
     * "This one is fine" — a dismissal keyed to element + rule + the exact offending text.
     *
     * Keying on the text hash rather than the offset means the dismissal survives edits elsewhere
     * in the field but returns if the flagged phrase itself comes back.
     */
    private function createIgnoresTable(): void
    {
        if ($this->db->tableExists(self::TABLE_IGNORES)) {
            return;
        }

        $this->createTable(self::TABLE_IGNORES, [
            'id' => $this->primaryKey(),
            'elementId' => $this->integer(),
            'siteId' => $this->integer(),
            'ruleId' => $this->string(128)->notNull(),
            'fieldHandle' => $this->string(255),
            'textHash' => $this->string(40)->notNull(),
            'note' => $this->text(),
            'creatorId' => $this->integer(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createIndex(null, self::TABLE_IGNORES, ['elementId', 'siteId', 'ruleId', 'textHash'], true);

        $this->addForeignKey(null, self::TABLE_IGNORES, ['elementId'], Table::ELEMENTS, ['id'], 'CASCADE', null);
        $this->addForeignKey(null, self::TABLE_IGNORES, ['siteId'], Table::SITES, ['id'], 'CASCADE', null);
        $this->addForeignKey(null, self::TABLE_IGNORES, ['creatorId'], Table::USERS, ['id'], 'SET NULL', null);
    }

    /**
     * Pro: proofread-by/at, cleared when the content changes.
     */
    private function createSignoffsTable(): void
    {
        if ($this->db->tableExists(self::TABLE_SIGNOFFS)) {
            return;
        }

        $this->createTable(self::TABLE_SIGNOFFS, [
            'id' => $this->primaryKey(),
            'elementId' => $this->integer()->notNull(),
            'siteId' => $this->integer()->notNull(),
            // Content hash at sign-off time; a mismatch means the sign-off is stale.
            'contentHash' => $this->string(40)->notNull(),
            'issueCount' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'note' => $this->text(),
            'creatorId' => $this->integer(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createIndex(null, self::TABLE_SIGNOFFS, ['elementId', 'siteId'], true);

        $this->addForeignKey(null, self::TABLE_SIGNOFFS, ['elementId'], Table::ELEMENTS, ['id'], 'CASCADE', null);
        $this->addForeignKey(null, self::TABLE_SIGNOFFS, ['siteId'], Table::SITES, ['id'], 'CASCADE', null);
        $this->addForeignKey(null, self::TABLE_SIGNOFFS, ['creatorId'], Table::USERS, ['id'], 'SET NULL', null);
    }

    /**
     * Term lists editors maintain on production, merged with the profile's project-config lists.
     *
     * Keyed by profile uid rather than id: profiles live in project config and have no row of their
     * own. Static so the upgrade migration can create the same table without repeating its shape.
     */
    public static function createTermListsTable(Migration $migration): void
    {
        if ($migration->db->tableExists(self::TABLE_TERM_LISTS)) {
            return;
        }

        $migration->createTable(self::TABLE_TERM_LISTS, [
            'id' => $migration->primaryKey(),
            'profileUid' => $migration->uid()->notNull(),
            // `rule:<ruleId>.<option>` for a rule's list, or `dictionary` for the spelling dictionary.
            'listKey' => $migration->string(255)->notNull(),
            'terms' => $migration->text(),
            'updatedById' => $migration->integer(),
            'dateCreated' => $migration->dateTime()->notNull(),
            'dateUpdated' => $migration->dateTime()->notNull(),
            'uid' => $migration->uid(),
        ]);

        $migration->createIndex(null, self::TABLE_TERM_LISTS, ['profileUid', 'listKey'], true);

        $migration->addForeignKey(null, self::TABLE_TERM_LISTS, ['updatedById'], Table::USERS, ['id'], 'SET NULL', null);
    }
}
