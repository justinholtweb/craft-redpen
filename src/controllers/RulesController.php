<?php

namespace justinholtweb\redpen\controllers;

use craft\web\Controller;
use justinholtweb\redpen\Plugin;
use yii\web\Response;

/**
 * The read-only rule reference.
 *
 * Separate from the profile editor on purpose: this answers "what can RedPen check?", which is the
 * first question anyone has, without making them open a profile to find out.
 */
class RulesController extends Controller
{
    public function beforeAction($action): bool
    {
        $this->requirePermission(Plugin::PERMISSION_REVIEW);

        return parent::beforeAction($action);
    }

    public function actionIndex(): Response
    {
        $plugin = Plugin::getInstance();

        return $this->renderTemplate('redpen/rules/index', [
            'rulesByCategory' => $plugin->rules->byCategory(),
            'profile' => $plugin->profiles->getDefault(),
            'isPro' => $plugin->isPro(),
        ]);
    }
}
