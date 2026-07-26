<?php

namespace justinholtweb\redpen\console\controllers;

use Craft;
use craft\console\Controller;
use craft\helpers\Console;
use justinholtweb\redpen\models\AuditConfig;
use justinholtweb\redpen\models\Issue;
use justinholtweb\redpen\Plugin;
use justinholtweb\redpen\records\AuditRecord;
use yii\console\ExitCode;

/**
 * Runs RedPen from the command line, for content freezes and CI.
 *
 * `--fail-on` is what makes this useful in a pipeline: the command exits non-zero when the content is
 * worse than a threshold, so a build can refuse to deploy copy that breaks the style guide.
 */
class CheckController extends Controller
{
    public $defaultAction = 'index';

    /**
     * @var string|null Site handle to check. Defaults to every site.
     */
    public ?string $site = null;

    /**
     * @var string|null Comma-separated section handles. Defaults to all sections.
     */
    public ?string $sections = null;

    /**
     * @var string|null Style profile handle to apply to everything, instead of per-element resolution.
     */
    public ?string $profile = null;

    /**
     * @var int|null Maximum entries to check.
     */
    public ?int $limit = null;

    /**
     * @var string|null Exit non-zero if any issue at this severity or worse is found: error, warning
     *                  or notice.
     */
    public ?string $failOn = null;

    /**
     * @var bool Print every issue rather than a summary.
     */
    public bool $verbose = false;

    /**
     * @var bool Store the run as an audit, so it shows up in the CP report.
     */
    public bool $store = false;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), [
            'site', 'sections', 'profile', 'limit', 'failOn', 'verbose', 'store',
        ]);
    }

    public function optionAliases(): array
    {
        return array_merge(parent::optionAliases(), [
            'f' => 'failOn',
            'v' => 'verbose',
            's' => 'site',
        ]);
    }

    /**
     * Checks content against the style guide.
     */
    public function actionIndex(): int
    {
        $plugin = Plugin::getInstance();

        if (!$plugin->isPro()) {
            $this->stderr("The console command requires RedPen Pro.\n", Console::FG_RED);

            return ExitCode::CONFIG;
        }

        $config = $this->buildConfig();

        if ($config === null) {
            return ExitCode::USAGE;
        }

        if ($this->failOn !== null && !in_array($this->failOn, Issue::SEVERITIES, true)) {
            $this->stderr("--fail-on must be one of: " . implode(', ', Issue::SEVERITIES) . "\n", Console::FG_RED);

            return ExitCode::USAGE;
        }

        $this->stdout("Checking content…\n", Console::FG_GREY);

        // Runs inline rather than on the queue: a CI job needs the answer before it exits.
        $record = $this->runInline($config);

        if ($record === null) {
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $this->report($record);

        if (!$this->store) {
            $plugin->audits->delete($record->id);
        } else {
            $this->stdout("\nStored as audit #{$record->id}.\n", Console::FG_GREY);
        }

        return $this->exitCodeFor($record);
    }

    private function runInline(AuditConfig $config): ?AuditRecord
    {
        $plugin = Plugin::getInstance();

        // Create the row without queueing a job, then run it here.
        $record = new AuditRecord();
        $record->status = AuditRecord::STATUS_PENDING;
        $record->siteId = $config->siteId;
        $record->profileHandle = $config->profileHandle;
        $record->config = json_encode($config->toArray());
        $record->save(false);

        try {
            return $plugin->audits->run($record->id, function(int $done, int $total) {
                $this->stdout("\r  {$done}/{$total} entries");
            });
        } catch (\Throwable $e) {
            $this->stderr("\nAudit failed: {$e->getMessage()}\n", Console::FG_RED);
            $plugin->audits->delete($record->id);

            return null;
        }
    }

    private function report(AuditRecord $record): void
    {
        $plugin = Plugin::getInstance();

        $this->stdout("\r" . str_repeat(' ', 40) . "\r");
        $this->stdout("\nChecked {$record->elementsChecked} entries ({$record->fieldsChecked} fields) in {$record->durationMs}ms\n");
        $this->stdout('Score: ' . ($record->score !== null ? $record->score : 'n/a') . "/100\n\n");

        $this->stdout('  ' . str_pad((string)$record->errorCount, 6) . "errors\n", $record->errorCount > 0 ? Console::FG_RED : Console::FG_GREY);
        $this->stdout('  ' . str_pad((string)$record->warningCount, 6) . "warnings\n", $record->warningCount > 0 ? Console::FG_YELLOW : Console::FG_GREY);
        $this->stdout('  ' . str_pad((string)$record->noticeCount, 6) . "notices\n", Console::FG_GREY);

        $breakdown = $plugin->audits->ruleBreakdown($record->id);

        if ($breakdown !== []) {
            $this->stdout("\nBy rule:\n");

            foreach ($breakdown as $row) {
                $this->stdout(sprintf("  %-6d %-36s %s\n", $row['total'], $row['ruleId'], $row['severity']));
            }
        }

        if (!$this->verbose) {
            return;
        }

        $issues = $plugin->audits->issues($record->id);

        if ($issues === []) {
            return;
        }

        $this->stdout("\nIssues:\n");
        $titles = $this->titlesFor(array_column($issues, 'elementId'));

        foreach ($issues as $issue) {
            $title = $titles[$issue['elementId']] ?? ('#' . $issue['elementId']);

            $this->stdout(sprintf(
                "  [%-7s] %s\n            %s\n            %s\n",
                $issue['severity'],
                $title,
                $issue['message'],
                trim(($issue['blockPath'] ?? '') . '  ' . ($issue['excerpt'] ?? '')),
            ));
        }
    }

    /**
     * @param int[] $elementIds
     * @return array<int, string>
     */
    private function titlesFor(array $elementIds): array
    {
        $ids = array_values(array_unique(array_filter($elementIds)));

        if ($ids === []) {
            return [];
        }

        $titles = [];

        foreach (\craft\elements\Entry::find()->id($ids)->status(null)->all() as $entry) {
            $titles[$entry->id] = (string)$entry->title;
        }

        return $titles;
    }

    private function buildConfig(): ?AuditConfig
    {
        $config = new AuditConfig();

        if ($this->site !== null) {
            $site = Craft::$app->getSites()->getSiteByHandle($this->site);

            if ($site === null) {
                $this->stderr("No site with handle “{$this->site}”.\n", Console::FG_RED);

                return null;
            }

            $config->siteId = $site->id;
        }

        if ($this->sections !== null) {
            $handles = array_values(array_filter(array_map('trim', explode(',', $this->sections))));

            foreach ($handles as $handle) {
                if (Craft::$app->getEntries()->getSectionByHandle($handle) === null) {
                    $this->stderr("No section with handle “{$handle}”.\n", Console::FG_RED);

                    return null;
                }
            }

            $config->sections = $handles;
        }

        if ($this->profile !== null) {
            if (Plugin::getInstance()->profiles->getByHandle($this->profile) === null) {
                $this->stderr("No style profile with handle “{$this->profile}”.\n", Console::FG_RED);

                return null;
            }

            $config->profileHandle = $this->profile;
        }

        $config->limit = $this->limit;

        return $config;
    }

    /**
     * Non-zero when the content is at or above the failure threshold.
     */
    private function exitCodeFor(AuditRecord $record): int
    {
        if ($this->failOn === null) {
            return ExitCode::OK;
        }

        $counts = [
            Issue::SEVERITY_ERROR => $record->errorCount,
            Issue::SEVERITY_WARNING => $record->warningCount,
            Issue::SEVERITY_NOTICE => $record->noticeCount,
        ];

        $threshold = Issue::severityRank($this->failOn);
        $offending = 0;

        foreach ($counts as $severity => $count) {
            if (Issue::severityRank($severity) >= $threshold) {
                $offending += $count;
            }
        }

        if ($offending === 0) {
            $this->stdout("\nNothing at {$this->failOn} or worse. Passing.\n", Console::FG_GREEN);

            return ExitCode::OK;
        }

        $this->stderr("\n{$offending} issues at {$this->failOn} or worse. Failing.\n", Console::FG_RED);

        return ExitCode::UNSPECIFIED_ERROR;
    }
}
