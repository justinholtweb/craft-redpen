<?php

namespace justinholtweb\redpen\records;

use craft\db\ActiveRecord;
use justinholtweb\redpen\migrations\Install;

/**
 * One site-wide scan.
 *
 * @property int $id
 * @property string $status
 * @property int|null $siteId
 * @property string|null $profileHandle
 * @property string|null $config
 * @property int $elementsChecked
 * @property int $fieldsChecked
 * @property int $issueCount
 * @property int $errorCount
 * @property int $warningCount
 * @property int $noticeCount
 * @property float|null $score
 * @property int|null $durationMs
 * @property string|null $error
 * @property int|null $creatorId
 * @property string|null $dateFinished
 */
class AuditRecord extends ActiveRecord
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_RUNNING = 'running';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';

    public static function tableName(): string
    {
        return Install::TABLE_AUDITS;
    }
}
