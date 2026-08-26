<?php

namespace justinholtweb\redpen\controllers;

use Craft;
use craft\elements\Entry;
use craft\web\Controller;
use justinholtweb\redpen\models\AuditConfig;
use justinholtweb\redpen\Plugin;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Site-wide audit runs and their reports.
 */
class AuditsController extends Controller
{
    public function beforeAction($action): bool
    {
        $this->requirePermission(Plugin::PERMISSION_AUDIT);

        if (!Plugin::getInstance()->isPro()) {
            throw new ForbiddenHttpException('Site-wide audits require RedPen Pro.');
        }

        return parent::beforeAction($action);
    }

    public function actionIndex(): Response
    {
        $plugin = Plugin::getInstance();

        return $this->renderTemplate('redpen/audits/index', [
            'audits' => $plugin->audits->recent(),
            'sectionOptions' => $this->sectionOptions(),
            'siteOptions' => $this->siteOptions(),
            'profileOptions' => $this->profileOptions(),
        ]);
    }

    public function actionDetail(int $id): Response
    {
        $plugin = Plugin::getInstance();
        $audit = $plugin->audits->getRecordById($id);

        if ($audit === null) {
            throw new NotFoundHttpException('Audit not found.');
        }

        $severity = Craft::$app->getRequest()->getQueryParam('severity');
        $ruleId = Craft::$app->getRequest()->getQueryParam('ruleId');

        $issues = $plugin->audits->issues($id, $severity, $ruleId);

        return $this->renderTemplate('redpen/audits/detail', [
            'audit' => $audit,
            'issues' => $issues,
            'breakdown' => $plugin->audits->ruleBreakdown($id),
            'worst' => $this->hydrate($plugin->audits->worstElements($id)),
            'entries' => $this->entriesFor(array_column($issues, 'elementId')),
            'severity' => $severity,
            'ruleId' => $ruleId,
        ]);
    }

    public function actionRun(): Response
    {
        $this->requirePostRequest();

        $request = Craft::$app->getRequest();

        $config = new AuditConfig([
            'siteId' => $request->getBodyParam('siteId') ? (int)$request->getBodyParam('siteId') : null,
            'sections' => array_values(array_filter(
                (array)$request->getBodyParam('sections', []),
                static fn($h) => is_string($h) && $h !== '',
            )),
            'profileHandle' => $request->getBodyParam('profileHandle') ?: null,
            'limit' => $request->getBodyParam('limit') ? (int)$request->getBodyParam('limit') : null,
        ]);

        $audit = Plugin::getInstance()->audits->queue($config);

        Craft::$app->getSession()->setNotice(Craft::t('redpen', 'Audit queued.'));

        return $this->redirect('redpen/audits/' . $audit->id);
    }

    public function actionDelete(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $id = (int)Craft::$app->getRequest()->getRequiredBodyParam('id');

        if (!Plugin::getInstance()->audits->delete($id)) {
            return $this->asFailure(Craft::t('redpen', 'Audit not found.'));
        }

        return $this->asSuccess(Craft::t('redpen', 'Audit deleted.'));
    }

    /**
     * Attaches entry titles and edit URLs to the worst-element rows.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function hydrate(array $rows): array
    {
        $entries = $this->entriesFor(array_column($rows, 'elementId'));

        return array_map(function(array $row) use ($entries) {
            $entry = $entries[$row['elementId']] ?? null;

            return $row + [
                'title' => $entry?->title ?? ('#' . $row['elementId']),
                'url' => $entry?->getCpEditUrl(),
            ];
        }, $rows);
    }

    /**
     * @param int[] $elementIds
     * @return array<int, Entry>
     */
    private function entriesFor(array $elementIds): array
    {
        $ids = array_values(array_unique(array_filter($elementIds)));

        if ($ids === []) {
            return [];
        }

        $entries = [];

        // One query for the whole page rather than one per row — a report with 500 issues would
        // otherwise make 500 element queries to print their titles.
        foreach (Entry::find()->id($ids)->status(null)->limit(null)->all() as $entry) {
            $entries[$entry->id] = $entry;
        }

        return $entries;
    }

    /**
     * @return array<int, array{label: string, value: string}>
     */
    private function sectionOptions(): array
    {
        $options = [];

        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            $options[] = ['label' => $section->name, 'value' => $section->handle];
        }

        return $options;
    }

    /**
     * @return array<int, array{label: string, value: string}>
     */
    private function siteOptions(): array
    {
        $options = [['label' => Craft::t('redpen', 'All sites'), 'value' => '']];

        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $options[] = ['label' => $site->name, 'value' => (string)$site->id];
        }

        return $options;
    }

    /**
     * @return array<int, array{label: string, value: string}>
     */
    private function profileOptions(): array
    {
        $options = [['label' => Craft::t('redpen', 'Resolve per entry (recommended)'), 'value' => '']];

        foreach (Plugin::getInstance()->profiles->all() as $profile) {
            $options[] = ['label' => $profile->name, 'value' => $profile->handle];
        }

        return $options;
    }
}
