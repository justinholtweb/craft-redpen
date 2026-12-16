<?php

namespace justinholtweb\redpen;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\base\Plugin as BasePlugin;
use craft\elements\Entry;
use craft\events\DefineHtmlEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\helpers\Html;
use craft\helpers\UrlHelper;
use craft\log\MonologTarget;
use craft\services\Dashboard;
use craft\services\UserPermissions;
use craft\web\UrlManager;
use justinholtweb\redpen\models\Issue;
use justinholtweb\redpen\models\Settings;
use justinholtweb\redpen\services\Audits;
use justinholtweb\redpen\services\Checkers;
use justinholtweb\redpen\services\Extractors;
use justinholtweb\redpen\services\Profiles;
use justinholtweb\redpen\services\Review;
use justinholtweb\redpen\services\Rules;
use justinholtweb\redpen\services\TermLists;
use justinholtweb\redpen\web\assets\panel\PanelAsset;
use justinholtweb\redpen\widgets\HealthWidget;
use yii\base\Event;

/**
 * RedPen — editorial QA for Craft.
 *
 * @property-read Audits $audits
 * @property-read Review $review
 * @property-read Rules $rules
 * @property-read Extractors $extractors
 * @property-read Checkers $checkers
 * @property-read Profiles $profiles
 * @property-read TermLists $termLists
 * @property-read Settings $settings
 *
 * @method Settings getSettings()
 */
class Plugin extends BasePlugin
{
    public const EDITION_LITE = 'lite';
    public const EDITION_PRO = 'pro';

    public const PERMISSION_REVIEW = 'redpen:review';
    public const PERMISSION_AUDIT = 'redpen:audit';
    public const PERMISSION_MANAGE_PROFILES = 'redpen:manageProfiles';

    /** Log category used by everything in the plugin. */
    public const LOG_CATEGORY = 'redpen';

    public string $schemaVersion = '1.1.0';
    public bool $hasCpSection = true;
    public bool $hasCpSettings = true;

    public static function editions(): array
    {
        return [
            self::EDITION_LITE,
            self::EDITION_PRO,
        ];
    }

    public static function config(): array
    {
        return [
            'components' => [
                'audits' => Audits::class,
                'review' => Review::class,
                'rules' => Rules::class,
                'extractors' => Extractors::class,
                'checkers' => Checkers::class,
                'profiles' => Profiles::class,
                'termLists' => TermLists::class,
            ],
        ];
    }

    public function init(): void
    {
        parent::init();

        $this->registerLogging();
        $this->registerCpUrlRules();
        $this->registerPermissions();
        $this->registerProjectConfigHandlers();
        $this->registerReviewPanel();
        $this->registerSaveValidation();
        $this->registerWidgets();
    }

    /**
     * Removes RedPen's own project-config key on uninstall.
     *
     * The install migration drops the tables, but style profiles live in project config under a
     * top-level `redpen` key that Craft knows nothing about — it only clears `plugins.redpen`. Without
     * this the key outlives the plugin: it shows up in every `project-config/diff` on every environment
     * from then on, and reinstalling silently resurrects the old profiles instead of giving the site a
     * fresh default.
     */
    public function afterUninstall(): void
    {
        parent::afterUninstall();

        Craft::$app->getProjectConfig()->remove(
            Profiles::CONFIG_ROOT,
            'Remove RedPen’s style profiles',
        );
    }

    /**
     * Adds the content-health dashboard widget.
     */
    private function registerWidgets(): void
    {
        Event::on(
            Dashboard::class,
            Dashboard::EVENT_REGISTER_WIDGET_TYPES,
            function(RegisterComponentTypesEvent $event) {
                $event->types[] = HealthWidget::class;
            }
        );
    }

    /**
     * Adds the review panel to the entry edit sidebar.
     */
    private function registerReviewPanel(): void
    {
        Event::on(
            Entry::class,
            Element::EVENT_DEFINE_SIDEBAR_HTML,
            function(DefineHtmlEvent $event) {
                /** @var Entry $entry */
                $entry = $event->sender;

                // An unsaved element has no id to review against, and the panel leans on Craft's
                // autosaved draft to see current content — so there is nothing useful to show yet.
                if ($entry->id === null) {
                    return;
                }

                if (!Craft::$app->getUser()->checkPermission(self::PERMISSION_REVIEW)) {
                    return;
                }

                /** @var Settings $settings */
                $settings = $this->getSettings();
                $view = Craft::$app->getView();
                $view->registerAssetBundle(PanelAsset::class);

                $panel = $view->renderTemplate('redpen/_panel', [
                    'elementId' => $entry->id,
                    'siteId' => $entry->siteId,
                    'checkOnLoad' => $settings->checkOnLoad,
                    // Dismissals apply to the canonical entry, so offer them only to people who can save it.
                    'canDismiss' => Craft::$app->getElements()->canSave($entry, Craft::$app->getUser()->getIdentity())
                        && (!$entry->getIsDerivative()
                            || Craft::$app->getElements()->canSave($entry->getCanonical(), Craft::$app->getUser()->getIdentity())),
                ]);

                $event->html .= Html::tag('fieldset', Html::tag('legend', Craft::t('redpen', 'RedPen'), [
                    'class' => 'h6',
                ]) . $panel);
            }
        );
    }

    /**
     * Evaluates content on save, and blocks the save when configured to.
     */
    private function registerSaveValidation(): void
    {
        Event::on(
            Entry::class,
            Element::EVENT_AFTER_VALIDATE,
            function(Event $event) {
                /** @var Entry $entry */
                $entry = $event->sender;

                if (!$this->shouldValidateOnSave($entry)) {
                    return;
                }

                $result = $this->review->reviewElement($entry);

                if (!$result->hasBlockingIssues()) {
                    return;
                }

                /** @var Settings $settings */
                $settings = $this->getSettings();

                if (!$settings->blockOnError) {
                    // Reported but not enforced, so the plugin does not refuse work it was not told to
                    // refuse. Always logged; flashed only when there is a session to flash to — a save
                    // during `resave/entries` or a queue job has no session, and asking for one there
                    // throws.
                    $message = Craft::t('redpen', 'RedPen found {count} issues that need attention.', [
                        'count' => $result->countAt(Issue::SEVERITY_ERROR),
                    ]);

                    Craft::info(sprintf('Entry %d: %s', $entry->id ?? 0, $message), self::LOG_CATEGORY);

                    if (!Craft::$app->getRequest()->getIsConsoleRequest()) {
                        Craft::$app->getSession()->setNotice($message);
                    }

                    return;
                }

                foreach ($result->issues as $issue) {
                    if ($issue->severity !== Issue::SEVERITY_ERROR) {
                        continue;
                    }

                    // Attribute the error to the field it came from so it renders inline where the
                    // editor can act on it, rather than only in the summary at the top.
                    $entry->addError($issue->fieldHandle() ?: 'title', $issue->message);
                }
            }
        );
    }

    /**
     * Whether a save-time review should run for this element.
     */
    private function shouldValidateOnSave(ElementInterface $element): bool
    {
        /** @var Settings $settings */
        $settings = $this->getSettings();

        if (!$this->isPro() || !$settings->checkOnSave) {
            return false;
        }

        // Drafts and revisions are work in progress and history respectively; blocking either would
        // make the editor unusable. Propagating and resaving are Craft's own bulk operations, where the
        // content has already been reviewed on the originating save.
        if ($element->getIsDraft() || $element->getIsRevision() || $element->propagating || $element->resaving) {
            return false;
        }

        // Only content going live gets held to the style guide.
        return $element->enabled && $element->getEnabledForSite();
    }

    /**
     * Keeps the profile cache in step with project config changes applied from a file.
     */
    private function registerProjectConfigHandlers(): void
    {
        Craft::$app->getProjectConfig()
            ->onAdd(Profiles::CONFIG_PATH . '.{uid}', [$this->profiles, 'handleChangedProfile'])
            ->onUpdate(Profiles::CONFIG_PATH . '.{uid}', [$this->profiles, 'handleChangedProfile'])
            ->onRemove(Profiles::CONFIG_PATH . '.{uid}', [$this->profiles, 'handleDeletedProfile']);
    }

    /**
     * Whether the Pro feature set is available.
     *
     * Every edition check in the plugin goes through here rather than calling `is()` directly, so
     * the Lite/Pro boundary is auditable in one place.
     */
    public function isPro(): bool
    {
        return $this->is(self::EDITION_PRO, '>=');
    }

    /**
     * Sends RedPen's log entries to a dedicated storage/logs/redpen.log target.
     */
    private function registerLogging(): void
    {
        /** @var Settings $settings */
        $settings = $this->getSettings();

        Craft::getLogger()->dispatcher->targets[] = new MonologTarget([
            'name' => self::LOG_CATEGORY,
            'categories' => [self::LOG_CATEGORY],
            'level' => $settings->logLevel,
            'logContext' => false,
            'allowLineBreaks' => true,
            'maxFiles' => 10,
        ]);
    }

    public function getCpNavItem(): ?array
    {
        $item = parent::getCpNavItem();
        $user = Craft::$app->getUser();

        $subnav = [];

        if ($this->isPro() && $user->checkPermission(self::PERMISSION_AUDIT)) {
            $subnav['audits'] = ['label' => Craft::t('redpen', 'Audits'), 'url' => 'redpen/audits'];
        }

        if ($user->checkPermission(self::PERMISSION_MANAGE_PROFILES)) {
            $subnav['profiles'] = ['label' => Craft::t('redpen', 'Style profiles'), 'url' => 'redpen/profiles'];
        }

        $subnav['rules'] = ['label' => Craft::t('redpen', 'Rules'), 'url' => 'redpen/rules'];

        if ($user->getIsAdmin()) {
            $subnav['settings'] = ['label' => Craft::t('redpen', 'Settings'), 'url' => 'redpen/settings'];
        }

        $item['subnav'] = $subnav;
        return $item;
    }

    protected function createSettingsModel(): Settings
    {
        return new Settings();
    }

    public function getSettingsResponse(): mixed
    {
        return Craft::$app->getResponse()->redirect(UrlHelper::cpUrl('redpen/settings'));
    }

    private function registerCpUrlRules(): void
    {
        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_CP_URL_RULES,
            function(RegisterUrlRulesEvent $event) {
                $event->rules['redpen'] = 'redpen/rules/index';
                $event->rules['redpen/rules'] = 'redpen/rules/index';
                $event->rules['redpen/profiles'] = 'redpen/profiles/index';
                $event->rules['redpen/profiles/new'] = 'redpen/profiles/edit';
                $event->rules['redpen/profiles/<handle:{handle}>'] = 'redpen/profiles/edit';
                $event->rules['redpen/profiles/<handle:{handle}>/terms'] = 'redpen/profiles/terms';
                $event->rules['redpen/audits'] = 'redpen/audits/index';
                $event->rules['redpen/audits/<id:\d+>'] = 'redpen/audits/detail';
                $event->rules['redpen/settings'] = 'redpen/settings/index';
            }
        );
    }

    private function registerPermissions(): void
    {
        Event::on(
            UserPermissions::class,
            UserPermissions::EVENT_REGISTER_PERMISSIONS,
            function(RegisterUserPermissionsEvent $event) {
                $permissions = [
                    self::PERMISSION_REVIEW => [
                        'label' => Craft::t('redpen', 'Review content against the style guide'),
                    ],
                ];

                if ($this->isPro()) {
                    $permissions[self::PERMISSION_AUDIT] = [
                        'label' => Craft::t('redpen', 'Run and view site-wide audits'),
                    ];
                }

                $permissions[self::PERMISSION_MANAGE_PROFILES] = [
                    'label' => Craft::t('redpen', 'Manage style profiles'),
                ];

                $event->permissions[] = [
                    'heading' => Craft::t('redpen', 'RedPen'),
                    'permissions' => $permissions,
                ];
            }
        );
    }
}
