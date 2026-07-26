<?php

namespace justinholtweb\redpen\records;

use craft\db\ActiveRecord;
use justinholtweb\redpen\migrations\Install;

/**
 * One issue found by an audit.
 *
 * @property int $id
 * @property int $auditId
 * @property int|null $elementId
 * @property int|null $siteId
 * @property string $ruleId
 * @property string $category
 * @property string $severity
 * @property string|null $fieldHandle
 * @property string|null $blockPath
 * @property string $message
 * @property string|null $excerpt
 * @property int|null $offset
 * @property int|null $length
 * @property string|null $suggestions
 * @property string|null $textHash
 */
class AuditIssueRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return Install::TABLE_ISSUES;
    }
}
