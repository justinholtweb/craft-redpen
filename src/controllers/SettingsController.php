<?php

namespace justinholtweb\redpen\controllers;

use Craft;
use craft\web\Controller;
use justinholtweb\redpen\checkers\LanguageToolChecker;
use justinholtweb\redpen\models\Settings;
use justinholtweb\redpen\Plugin;
use yii\web\Response;

/**
 * The settings screen.
 */
class SettingsController extends Controller
{
    public function beforeAction($action): bool
    {
        $this->requireAdmin();

        return parent::beforeAction($action);
    }

    public function actionIndex(): Response
    {
        return $this->renderTemplate('redpen/settings/index', $this->variables());
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();

        $plugin = Plugin::getInstance();
        $posted = (array)Craft::$app->getRequest()->getBodyParam('settings', []);

        // An unchecked checkbox group posts nothing at all, which would otherwise read as "leave the
        // backends alone" instead of "turn them all off".
        $posted['backends'] = array_values(array_filter((array)($posted['backends'] ?? [])));

        if (!Craft::$app->getPlugins()->savePluginSettings($plugin, $posted)) {
            Craft::$app->getSession()->setError(Craft::t('redpen', 'Couldn’t save settings.'));

            return $this->renderTemplate('redpen/settings/index', $this->variables());
        }

        Craft::$app->getSession()->setNotice(Craft::t('redpen', 'Settings saved.'));

        return $this->redirectToPostedUrl();
    }

    /**
     * Confirms the configured LanguageTool server is reachable and speaks the protocol.
     *
     * Worth its own button: "no findings" and "the server is unreachable" look identical from the
     * review panel, and an admin should not have to guess which one they are looking at.
     */
    public function actionTestLanguageTool(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $checker = Plugin::getInstance()->checkers->get(Settings::BACKEND_LANGUAGETOOL);

        if (!$checker instanceof LanguageToolChecker) {
            return $this->asFailure(Craft::t('redpen', 'The LanguageTool backend isn’t registered.'));
        }

        $result = $checker->testConnection(Craft::$app->getRequest()->getBodyParam('endpoint'));

        return $result['ok']
            ? $this->asSuccess($result['message'])
            : $this->asFailure($result['message']);
    }

    /**
     * @return array<string, mixed>
     */
    private function variables(): array
    {
        $plugin = Plugin::getInstance();
        $checkers = [];

        foreach ($plugin->checkers->all() as $handle => $checker) {
            $checkers[$handle] = [
                'label' => $checker->label(),
                'available' => $checker->isAvailable(),
                'reason' => $checker->unavailableReason(),
            ];
        }

        return [
            'settings' => $plugin->getSettings(),
            'isPro' => $plugin->isPro(),
            'checkers' => $checkers,
            'backendOptions' => [
                ['label' => Craft::t('redpen', 'Style rules (built in)'), 'value' => Settings::BACKEND_RULES],
                ['label' => Craft::t('redpen', 'LanguageTool (self-hosted)'), 'value' => Settings::BACKEND_LANGUAGETOOL],
                ['label' => Craft::t('redpen', 'AI grammar review'), 'value' => Settings::BACKEND_LLM],
            ],
            'providerOptions' => [
                ['label' => 'Anthropic (Claude)', 'value' => Settings::LLM_PROVIDER_ANTHROPIC],
                ['label' => 'OpenAI', 'value' => Settings::LLM_PROVIDER_OPENAI],
            ],
            'logLevelOptions' => [
                ['label' => 'Error', 'value' => 'error'],
                ['label' => 'Warning', 'value' => 'warning'],
                ['label' => 'Info', 'value' => 'info'],
                ['label' => 'Debug', 'value' => 'debug'],
            ],
        ];
    }
}
