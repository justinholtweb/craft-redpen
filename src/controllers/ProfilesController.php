<?php

namespace justinholtweb\redpen\controllers;

use Craft;
use craft\web\Controller;
use justinholtweb\redpen\models\Issue;
use justinholtweb\redpen\models\Profile;
use justinholtweb\redpen\Plugin;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Style profile CRUD.
 */
class ProfilesController extends Controller
{
    public function beforeAction($action): bool
    {
        $this->requirePermission(Plugin::PERMISSION_MANAGE_PROFILES);

        return parent::beforeAction($action);
    }

    public function actionIndex(): Response
    {
        $plugin = Plugin::getInstance();

        return $this->renderTemplate('redpen/profiles/index', [
            'profiles' => $plugin->profiles->all(),
            'isPro' => $plugin->isPro(),
            'ruleCount' => count($plugin->rules->all()),
            'allowAdminChanges' => $this->adminChangesAllowed(),
        ]);
    }

    public function actionEdit(?string $handle = null, ?Profile $profile = null): Response
    {
        $plugin = Plugin::getInstance();

        // Profiles are project config, which is read-only where admin changes are off. The term lists
        // are the part that can still change there, so send editors to them instead of a form that
        // would fail on save.
        if (!$this->adminChangesAllowed()) {
            if ($handle === null) {
                throw new ForbiddenHttpException('Style profiles can’t be created in this environment.');
            }

            return $this->redirect('redpen/profiles/' . $handle . '/terms');
        }

        if ($profile === null) {
            if ($handle !== null) {
                $profile = $plugin->profiles->getByHandle($handle);

                if ($profile === null) {
                    throw new NotFoundHttpException('Style profile not found.');
                }
            } else {
                // A new profile starts from the library defaults rather than empty, so the editor sees
                // a working configuration instead of every rule switched off.
                $profile = new Profile(['rules' => $plugin->rules->defaults()]);
            }
        }

        // Multiple profiles are a Pro capability. Editing the existing default is always allowed, so a
        // Lite site can still tune its own style guide.
        if (!$plugin->isPro() && $profile->uid === '' && $plugin->profiles->all() !== []) {
            throw new ForbiddenHttpException('Multiple style profiles require RedPen Pro.');
        }

        return $this->renderTemplate('redpen/profiles/_edit', [
            'profile' => $profile,
            'isNew' => $profile->uid === '',
            'rulesByCategory' => $plugin->rules->byCategory(),
            'severityOptions' => $this->severityOptions(),
            'sectionOptions' => $this->sectionOptions(),
            'siteOptions' => $this->siteOptions(),
            'isPro' => $plugin->isPro(),
        ]);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $this->requireAdminChanges();

        $request = Craft::$app->getRequest();
        $plugin = Plugin::getInstance();

        $uid = $request->getBodyParam('uid', '');
        $profile = $uid !== '' ? $plugin->profiles->getByUid($uid) : null;

        if ($profile === null) {
            $profile = new Profile();
        }

        $profile->name = (string)$request->getBodyParam('name', '');
        $profile->handle = (string)$request->getBodyParam('handle', '');
        $profile->description = $request->getBodyParam('description') ?: null;
        $profile->isDefault = (bool)$request->getBodyParam('isDefault', false);
        $profile->dictionary = (string)$request->getBodyParam('dictionary', '');
        $profile->sections = array_values((array)$request->getBodyParam('sections', []));
        $profile->siteIds = array_map('intval', array_values((array)$request->getBodyParam('siteIds', [])));
        $profile->excludedFields = $this->parseList((string)$request->getBodyParam('excludedFields', ''));
        $profile->rules = $this->parseRules((array)$request->getBodyParam('rules', []));

        if (!$plugin->profiles->save($profile)) {
            Craft::$app->getSession()->setError(Craft::t('redpen', 'Couldn’t save style profile.'));

            // Re-render with the submitted values so the editor does not lose their work.
            Craft::$app->getUrlManager()->setRouteParams(['profile' => $profile]);

            return null;
        }

        Craft::$app->getSession()->setNotice(Craft::t('redpen', 'Style profile saved.'));

        return $this->redirectToPostedUrl($profile);
    }

    public function actionDelete(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $this->requireAdminChanges();

        $uid = (string)Craft::$app->getRequest()->getRequiredBodyParam('uid');
        $plugin = Plugin::getInstance();
        $profile = $plugin->profiles->getByUid($uid);

        if ($profile === null) {
            return $this->asFailure(Craft::t('redpen', 'Style profile not found.'));
        }

        // Deleting the last profile would leave checks running on synthesised library defaults, which
        // silently discards the site's configuration. Make them create a replacement first.
        if (count($plugin->profiles->all()) === 1) {
            return $this->asFailure(Craft::t('redpen', 'You can’t delete your only style profile.'));
        }

        $plugin->profiles->delete($profile);

        return $this->asSuccess(Craft::t('redpen', 'Style profile deleted.'));
    }

    /**
     * The term lists editors maintain in the database, which can change in any environment.
     */
    public function actionTerms(string $handle): Response
    {
        $plugin = Plugin::getInstance();
        $profile = $plugin->profiles->getByHandle($handle);

        if ($profile === null) {
            throw new NotFoundHttpException('Style profile not found.');
        }

        $lists = [];

        foreach ($plugin->termLists->definitions() as $key => $definition) {
            $rule = $definition['ruleId'] !== null ? $plugin->rules->get($definition['ruleId']) : null;

            if ($rule !== null) {
                $configured = $profile->rules[$rule->id()]['options'][$definition['option']] ?? '';
                $base = is_string($configured) ? $configured : '';
                $enabled = $profile->isRuleEnabled($rule);
            } else {
                $base = $profile->dictionary;
                $enabled = true;
            }

            $lists[$key] = $definition + [
                'value' => $profile->liveLists[$key] ?? '',
                'base' => trim($base),
                'enabled' => $enabled,
            ];
        }

        return $this->renderTemplate('redpen/profiles/_terms', [
            'profile' => $profile,
            'lists' => $lists,
            'canEditProfile' => $this->adminChangesAllowed(),
        ]);
    }

    public function actionSaveTerms(): ?Response
    {
        $this->requirePostRequest();

        $request = Craft::$app->getRequest();
        $plugin = Plugin::getInstance();
        $profile = $plugin->profiles->getByUid((string)$request->getRequiredBodyParam('uid'));

        if ($profile === null) {
            throw new NotFoundHttpException('Style profile not found.');
        }

        $posted = $request->getBodyParam('lists', []);
        $lists = [];

        foreach (is_array($posted) ? $posted : [] as $key => $terms) {
            if (is_string($terms)) {
                $lists[(string)$key] = $terms;
            }
        }

        if (!$plugin->termLists->save($profile->uid, $lists)) {
            Craft::$app->getSession()->setError(Craft::t('redpen', 'Couldn’t save term lists.'));

            return null;
        }

        Craft::$app->getSession()->setNotice(Craft::t('redpen', 'Term lists saved.'));

        return $this->redirectToPostedUrl();
    }

    private function adminChangesAllowed(): bool
    {
        return Craft::$app->getConfig()->getGeneral()->allowAdminChanges;
    }

    private function requireAdminChanges(): void
    {
        if (!$this->adminChangesAllowed()) {
            throw new ForbiddenHttpException('Style profiles can’t be changed in this environment.');
        }
    }

    /**
     * Normalises the posted rule grid into the profile's stored shape.
     *
     * @param array<string, mixed> $posted
     * @return array<string, array{enabled: bool, severity: string, options: array<string, mixed>}>
     */
    private function parseRules(array $posted): array
    {
        $rules = [];
        $library = Plugin::getInstance()->rules;

        foreach ($posted as $ruleId => $config) {
            $rule = $library->get((string)$ruleId);

            // Ignore anything not in the library, so a stale form or a removed third-party rule cannot
            // write junk into project config.
            if ($rule === null || !is_array($config)) {
                continue;
            }

            $severity = (string)($config['severity'] ?? $rule->defaultSeverity());

            if (!in_array($severity, Issue::SEVERITIES, true)) {
                $severity = $rule->defaultSeverity();
            }

            $rules[$ruleId] = [
                'enabled' => (bool)($config['enabled'] ?? false),
                'severity' => $severity,
                'options' => $this->parseOptions($rule->options(), (array)($config['options'] ?? [])),
            ];
        }

        return $rules;
    }

    /**
     * Casts each posted option to the type its rule declared.
     *
     * @param array<string, array<string, mixed>> $definitions
     * @param array<string, mixed> $posted
     * @return array<string, mixed>
     */
    private function parseOptions(array $definitions, array $posted): array
    {
        $options = [];

        foreach ($definitions as $handle => $definition) {
            $value = $posted[$handle] ?? ($definition['default'] ?? null);

            $options[$handle] = match ($definition['type'] ?? 'text') {
                'boolean' => (bool)$value,
                'number' => $this->clampNumber($value, $definition),
                default => (string)$value,
            };
        }

        return $options;
    }

    private function clampNumber(mixed $value, array $definition): int
    {
        $number = (int)$value;

        if (isset($definition['min'])) {
            $number = max((int)$definition['min'], $number);
        }

        if (isset($definition['max'])) {
            $number = min((int)$definition['max'], $number);
        }

        return $number;
    }

    /**
     * @return string[]
     */
    private function parseList(string $value): array
    {
        $items = preg_split('/[\r\n,]+/', $value) ?: [];

        return array_values(array_filter(array_map('trim', $items)));
    }

    /**
     * @return array<int, array{label: string, value: string}>
     */
    private function severityOptions(): array
    {
        return [
            ['label' => Craft::t('redpen', 'Notice'), 'value' => Issue::SEVERITY_NOTICE],
            ['label' => Craft::t('redpen', 'Warning'), 'value' => Issue::SEVERITY_WARNING],
            ['label' => Craft::t('redpen', 'Error'), 'value' => Issue::SEVERITY_ERROR],
        ];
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
        $options = [];

        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $options[] = ['label' => $site->name, 'value' => (string)$site->id];
        }

        return $options;
    }
}
