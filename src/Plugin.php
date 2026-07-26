<?php

namespace justinholtweb\redpen;

use Craft;
use craft\base\Plugin as BasePlugin;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\helpers\UrlHelper;
use craft\log\MonologTarget;
use craft\services\UserPermissions;
use craft\web\UrlManager;
use justinholtweb\redpen\models\Settings;
use justinholtweb\redpen\services\Checkers;
use justinholtweb\redpen\services\Extractors;
use justinholtweb\redpen\services\Profiles;
use justinholtweb\redpen\services\Review;
use justinholtweb\redpen\services\Rules;
use yii\base\Event;

/**
 * RedPen — editorial QA for Craft.
 *
 * @property-read Review $review
 * @property-read Rules $rules
 * @property-read Extractors $extractors
 * @property-read Checkers $checkers
 * @property-read Profiles $profiles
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

    public string $schemaVersion = '1.0.0';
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
                'review' => Review::class,
                'rules' => Rules::class,
                'extractors' => Extractors::class,
                'checkers' => Checkers::class,
                'profiles' => Profiles::class,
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

        // With no subnav entries the section is unreachable anyway, so hide it entirely.
        if ($subnav === []) {
            return null;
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
