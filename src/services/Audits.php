<?php

namespace justinholtweb\redpen\services;

use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\elements\Entry;
use craft\helpers\Db;
use justinholtweb\redpen\jobs\AuditJob;
use justinholtweb\redpen\migrations\Install;
use justinholtweb\redpen\models\AuditConfig;
use justinholtweb\redpen\models\Issue;
use justinholtweb\redpen\Plugin;
use justinholtweb\redpen\records\AuditRecord;
use Throwable;

/**
 * Site-wide audits: queue one, run it in batches, store what it found.
 *
 * A run does the same thing the panel does, over every entry — so the numbers on the report and the
 * numbers in the sidebar always agree.
 */
class Audits extends Component
{
    /**
     * Elements per batch. Small enough that a run recovers from a timeout without losing much, large
     * enough that the queue is not the bottleneck.
     */
    public int $batchSize = 25;

    /**
     * Creates a pending audit and pushes it onto the queue.
     */
    public function queue(AuditConfig $config): AuditRecord
    {
        $record = new AuditRecord();
        $record->status = AuditRecord::STATUS_PENDING;
        $record->siteId = $config->siteId;
        $record->profileHandle = $config->profileHandle;
        $record->config = json_encode($config->toArray());
        $record->creatorId = Craft::$app->getUser()->getId();
        $record->save(false);

        Craft::$app->getQueue()->push(new AuditJob(['auditId' => $record->id]));

        return $record;
    }

    /**
     * Runs an audit to completion.
     *
     * `$progress` is called with (done, total) after each batch so the queue job can report progress.
     */
    public function run(int $auditId, ?callable $progress = null): AuditRecord
    {
        $record = $this->getRecordById($auditId);

        if ($record === null) {
            throw new \RuntimeException("Audit {$auditId} not found.");
        }

        $config = AuditConfig::fromArray(json_decode((string)$record->config, true) ?: []);
        $started = microtime(true);

        $record->status = AuditRecord::STATUS_RUNNING;
        $record->save(false);

        try {
            $this->execute($record, $config, $progress);
        } catch (Throwable $e) {
            $record->status = AuditRecord::STATUS_FAILED;
            // Some exceptions (QueryAbortedException among them) carry no message at all, which
            // left both the record and the log saying only "failed".
            $message = $e->getMessage() !== '' ? $e->getMessage() : get_class($e);
            $record->error = $message;
            $record->durationMs = (int)round((microtime(true) - $started) * 1000);
            $record->dateFinished = Db::prepareDateForDb(new \DateTime());
            $record->save(false);

            Craft::error('Audit ' . $auditId . ' failed: ' . $message, Plugin::LOG_CATEGORY);

            throw $e;
        }

        $record->status = AuditRecord::STATUS_COMPLETED;
        $record->durationMs = (int)round((microtime(true) - $started) * 1000);
        $record->dateFinished = Db::prepareDateForDb(new \DateTime());
        $record->save(false);

        return $record;
    }

    /**
     * Walks the matching elements in batches, reviewing each and storing its issues.
     */
    private function execute(AuditRecord $record, AuditConfig $config, ?callable $progress): void
    {
        $plugin = Plugin::getInstance();
        $query = $this->query($config);
        $total = (int)$query->count();

        $counts = [
            Issue::SEVERITY_ERROR => 0,
            Issue::SEVERITY_WARNING => 0,
            Issue::SEVERITY_NOTICE => 0,
        ];

        $elementsChecked = 0;
        $fieldsChecked = 0;
        $issueCount = 0;
        $scoreTotal = 0.0;
        $rows = [];

        $profile = $config->profileHandle !== null
            ? $plugin->profiles->getByHandle($config->profileHandle)
            : null;

        foreach (Db::batch($query, $this->batchSize) as $batch) {
            foreach ($batch as $element) {
                // Each element resolves its own profile unless the audit pinned one, so a run reflects
                // the per-section assignments rather than flattening them.
                $result = $plugin->review->reviewElement($element, $profile);

                $elementsChecked++;
                $fieldsChecked += $result->fragmentCount;
                $issueCount += $result->count();
                $scoreTotal += $result->score();

                foreach ($result->issues as $issue) {
                    $counts[$issue->severity] = ($counts[$issue->severity] ?? 0) + 1;
                    $rows[] = $this->issueRow($record->id, $element, $issue);
                }
            }

            // Insert per batch rather than at the end: an audit over a large site would otherwise hold
            // every issue in memory before writing anything.
            $this->insertIssues($rows);
            $rows = [];

            if ($progress !== null) {
                $progress($elementsChecked, $total);
            }
        }

        $this->insertIssues($rows);

        $record->elementsChecked = $elementsChecked;
        $record->fieldsChecked = $fieldsChecked;
        $record->issueCount = $issueCount;
        $record->errorCount = $counts[Issue::SEVERITY_ERROR];
        $record->warningCount = $counts[Issue::SEVERITY_WARNING];
        $record->noticeCount = $counts[Issue::SEVERITY_NOTICE];
        // The site score is the mean of its entries' scores, so one terrible page cannot sink an
        // otherwise healthy site and a thousand clean pages cannot hide a terrible one.
        $record->score = $elementsChecked > 0 ? round($scoreTotal / $elementsChecked, 2) : null;
        $record->save(false);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function insertIssues(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $columns = array_keys($rows[0]);

        Craft::$app->getDb()->createCommand()
            ->batchInsert(Install::TABLE_ISSUES, $columns, array_map('array_values', $rows))
            ->execute();
    }

    /**
     * @return array<string, mixed>
     */
    private function issueRow(int $auditId, ElementInterface $element, Issue $issue): array
    {
        $now = Db::prepareDateForDb(new \DateTime());

        return [
            'auditId' => $auditId,
            'elementId' => $element->id,
            'siteId' => $element->siteId,
            'ruleId' => $issue->ruleId,
            'category' => $issue->category,
            'severity' => $issue->severity,
            'fieldHandle' => $issue->fieldHandle() ?: null,
            'blockPath' => $issue->path() ?: null,
            'message' => $issue->message,
            'excerpt' => $issue->excerpt,
            'offset' => $issue->offset,
            'length' => $issue->length,
            'suggestions' => $issue->suggestions !== [] ? json_encode($issue->suggestions) : null,
            'textHash' => $issue->textHash(),
            'dateCreated' => $now,
            'dateUpdated' => $now,
            'uid' => \craft\helpers\StringHelper::UUID(),
        ];
    }

    /**
     * The element query an audit runs over.
     */
    private function query(AuditConfig $config): \craft\elements\db\ElementQueryInterface
    {
        $query = Entry::find()
            ->siteId($config->siteId ?? '*')
            ->unique()
            // Disabled entries are still content someone will publish, and drafts belong to their
            // author — so audit what is live plus what is merely switched off, never drafts.
            ->status(null)
            ->drafts(false)
            ->revisions(false)
            ->orderBy(['elements.id' => SORT_ASC]);

        if ($config->sections !== []) {
            $query->section($config->sections);
        }

        if ($config->limit !== null) {
            $query->limit($config->limit);
        }

        return $query;
    }

    public function getRecordById(int $id): ?AuditRecord
    {
        return AuditRecord::findOne(['id' => $id]);
    }

    /**
     * Recent audits, newest first.
     *
     * @return AuditRecord[]
     */
    public function recent(int $limit = 50): array
    {
        /** @var AuditRecord[] $records Yii's ActiveQuery is untyped; the query is scoped to this record. */
        $records = AuditRecord::find()
            // `id` breaks the tie: two audits started in the same second sort arbitrarily on
            // dateCreated alone, which makes "the latest one" wrong at random.
            ->orderBy(['dateCreated' => SORT_DESC, 'id' => SORT_DESC])
            ->limit($limit)
            ->all();

        return $records;
    }

    /**
     * The most recent completed audit, for the dashboard widget.
     */
    public function latestCompleted(?int $siteId = null): ?AuditRecord
    {
        $query = AuditRecord::find()
            ->where(['status' => AuditRecord::STATUS_COMPLETED])
            ->orderBy(['dateCreated' => SORT_DESC, 'id' => SORT_DESC]);

        if ($siteId !== null) {
            $query->andWhere(['siteId' => $siteId]);
        }

        /** @var AuditRecord|null $record Yii's ActiveQuery is untyped; the query is scoped to this record. */
        $record = $query->one();

        return $record;
    }

    /**
     * Scores of recent completed audits, oldest first, for the widget's trend line.
     *
     * @return array<int, array{date: string, score: float}>
     */
    public function scoreTrend(int $limit = 12, ?int $siteId = null): array
    {
        $query = (new Query())
            ->select(['dateCreated', 'score'])
            ->from([Install::TABLE_AUDITS])
            ->where(['status' => AuditRecord::STATUS_COMPLETED])
            ->andWhere(['not', ['score' => null]])
            ->orderBy(['dateCreated' => SORT_DESC, 'id' => SORT_DESC])
            ->limit($limit);

        if ($siteId !== null) {
            $query->andWhere(['siteId' => $siteId]);
        }

        $rows = array_reverse($query->all());

        return array_map(fn(array $row) => [
            'date' => (string)$row['dateCreated'],
            'score' => (float)$row['score'],
        ], $rows);
    }

    /**
     * An audit's issues, grouped for the report screen.
     *
     * @return array<int, array<string, mixed>>
     */
    public function issues(int $auditId, ?string $severity = null, ?string $ruleId = null): array
    {
        $query = (new Query())
            ->select([
                'i.id', 'i.elementId', 'i.siteId', 'i.ruleId', 'i.category', 'i.severity',
                'i.fieldHandle', 'i.blockPath', 'i.message', 'i.excerpt', 'i.textHash',
            ])
            ->from([Install::TABLE_ISSUES . ' i'])
            ->where(['i.auditId' => $auditId])
            ->orderBy(['i.severity' => SORT_DESC, 'i.elementId' => SORT_ASC]);

        if ($severity !== null) {
            $query->andWhere(['i.severity' => $severity]);
        }

        if ($ruleId !== null) {
            $query->andWhere(['i.ruleId' => $ruleId]);
        }

        return $query->all();
    }

    /**
     * Issue counts per rule for an audit, worst first.
     *
     * @return array<int, array{ruleId: string, category: string, severity: string, total: int}>
     */
    public function ruleBreakdown(int $auditId): array
    {
        $rows = (new Query())
            ->select(['ruleId', 'category', 'severity', 'total' => 'COUNT(*)'])
            ->from([Install::TABLE_ISSUES])
            ->where(['auditId' => $auditId])
            ->groupBy(['ruleId', 'category', 'severity'])
            ->orderBy(['total' => SORT_DESC])
            ->all();

        return array_map(fn(array $row) => [
            'ruleId' => (string)$row['ruleId'],
            'category' => (string)$row['category'],
            'severity' => (string)$row['severity'],
            'total' => (int)$row['total'],
        ], $rows);
    }

    /**
     * The entries with the most issues in an audit.
     *
     * @return array<int, array{elementId: int, siteId: int, total: int, errors: int}>
     */
    public function worstElements(int $auditId, int $limit = 20): array
    {
        $rows = (new Query())
            ->select([
                'elementId',
                'siteId',
                'total' => 'COUNT(*)',
                'errors' => 'SUM(CASE WHEN severity = \'error\' THEN 1 ELSE 0 END)',
            ])
            ->from([Install::TABLE_ISSUES])
            ->where(['auditId' => $auditId])
            ->groupBy(['elementId', 'siteId'])
            ->orderBy(['errors' => SORT_DESC, 'total' => SORT_DESC])
            ->limit($limit)
            ->all();

        return array_map(fn(array $row) => [
            'elementId' => (int)$row['elementId'],
            'siteId' => (int)$row['siteId'],
            'total' => (int)$row['total'],
            'errors' => (int)$row['errors'],
        ], $rows);
    }

    public function delete(int $auditId): bool
    {
        $record = $this->getRecordById($auditId);

        if ($record === null) {
            return false;
        }

        // Issues go with it via the foreign key's cascade.
        return (bool)$record->delete();
    }
}
