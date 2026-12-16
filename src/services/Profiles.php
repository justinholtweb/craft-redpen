<?php

namespace justinholtweb\redpen\services;

use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use craft\elements\Entry;
use craft\events\ConfigEvent;
use craft\helpers\StringHelper;
use justinholtweb\redpen\models\Profile;
use justinholtweb\redpen\Plugin;
use Throwable;

/**
 * Style profiles, stored in project config.
 *
 * Project config rather than a table, so a style guide travels with the rest of a site's configuration
 * instead of being re-entered by hand in every environment. The exception is term lists editors keep
 * current on production, which live in the database; see TermLists.
 */
class Profiles extends Component
{
    /**
     * The plugin's own top-level project-config key. Removed wholesale on uninstall.
     */
    public const CONFIG_ROOT = 'redpen';

    /**
     * Root project-config path. Profiles live at `redpen.profiles.<uid>`.
     */
    public const CONFIG_PATH = self::CONFIG_ROOT . '.profiles';

    /** @var array<string, Profile>|null Keyed by uid. */
    private ?array $profiles = null;

    /**
     * Every profile, keyed by handle.
     *
     * @return array<string, Profile>
     */
    public function all(): array
    {
        $byHandle = [];

        foreach ($this->allByUid() as $profile) {
            $byHandle[$profile->handle] = $profile;
        }

        return $byHandle;
    }

    /**
     * @return array<string, Profile>
     */
    public function allByUid(): array
    {
        if ($this->profiles !== null) {
            return $this->profiles;
        }

        $config = Craft::$app->getProjectConfig()->get(self::CONFIG_PATH) ?? [];
        $liveLists = Plugin::getInstance()->termLists->all();
        $profiles = [];

        foreach ($config as $uid => $row) {
            if (!is_array($row)) {
                continue;
            }

            $profiles[$uid] = $this->fromConfig((string)$uid, $row);
            $profiles[$uid]->liveLists = $liveLists[(string)$uid] ?? [];
        }

        return $this->profiles = $profiles;
    }

    public function getByHandle(string $handle): ?Profile
    {
        return $this->all()[$handle] ?? null;
    }

    public function getByUid(string $uid): ?Profile
    {
        return $this->allByUid()[$uid] ?? null;
    }

    /**
     * The profile marked default, or a synthesised one if the site has configured nothing.
     *
     * Never returns null: a check must always have a profile to run against, and a brand-new install
     * has no saved profiles at all.
     */
    public function getDefault(): Profile
    {
        foreach ($this->allByUid() as $profile) {
            if ($profile->isDefault) {
                return $profile;
            }
        }

        // Fall back to the first saved profile before synthesising one, so a site that unset
        // `isDefault` still gets its own configuration rather than library defaults.
        $first = array_values($this->allByUid())[0] ?? null;

        return $first ?? Profile::createDefault();
    }

    /**
     * The profile that applies to an element.
     *
     * Resolution runs most-specific first: a profile scoped to this element's section wins over one
     * scoped only to its site, which wins over the default. Section scoping is a Pro capability, so in
     * Lite this always resolves to the default.
     */
    public function forElement(ElementInterface $element): Profile
    {
        if (!Plugin::getInstance()->isPro()) {
            return $this->getDefault();
        }

        $sectionHandle = $this->sectionHandle($element);
        $siteId = $element->siteId;

        $candidates = $this->allByUid();

        // Section + site.
        foreach ($candidates as $profile) {
            if ($sectionHandle !== null
                && in_array($sectionHandle, $profile->sections, true)
                && $profile->siteIds !== []
                && in_array($siteId, $profile->siteIds, true)
            ) {
                return $profile;
            }
        }

        // Section, any site.
        foreach ($candidates as $profile) {
            if ($sectionHandle !== null
                && in_array($sectionHandle, $profile->sections, true)
                && $profile->siteIds === []
            ) {
                return $profile;
            }
        }

        // Site, any section.
        foreach ($candidates as $profile) {
            if ($profile->sections === []
                && $profile->siteIds !== []
                && in_array($siteId, $profile->siteIds, true)
            ) {
                return $profile;
            }
        }

        return $this->getDefault();
    }

    /**
     * Saves a profile to project config.
     */
    public function save(Profile $profile, bool $runValidation = true): bool
    {
        if ($runValidation && !$profile->validate()) {
            return false;
        }

        $isNew = $profile->uid === '';

        if ($isNew) {
            $profile->uid = StringHelper::UUID();
        }

        // Exactly one default. Clearing the others first keeps `getDefault()` deterministic.
        if ($profile->isDefault) {
            $this->clearOtherDefaults($profile->uid);
        }

        Craft::$app->getProjectConfig()->set(
            self::CONFIG_PATH . '.' . $profile->uid,
            $profile->toProjectConfig(),
            "Save RedPen style profile “{$profile->handle}”",
        );

        $this->profiles = null;

        return true;
    }

    public function delete(Profile $profile): bool
    {
        if ($profile->uid === '') {
            return false;
        }

        Craft::$app->getProjectConfig()->remove(
            self::CONFIG_PATH . '.' . $profile->uid,
            "Delete RedPen style profile “{$profile->handle}”",
        );

        $this->profiles = null;

        return true;
    }

    /**
     * Handles a profile appearing or changing in project config.
     */
    public function handleChangedProfile(ConfigEvent $event): void
    {
        // Nothing to mirror into the database — profiles are read straight from project config. The
        // cache just has to go, or the next read serves the pre-change version.
        $this->profiles = null;
    }

    public function handleDeletedProfile(ConfigEvent $event): void
    {
        // Runs wherever the deletion is applied, so each environment drops its own live term lists.
        $uid = $event->tokenMatches[0] ?? null;

        if (is_string($uid) && $uid !== '') {
            Plugin::getInstance()->termLists->deleteForProfile($uid);
        }

        $this->profiles = null;
    }

    /**
     * Builds a profile model from its project-config row.
     *
     * @param array<string, mixed> $row
     */
    private function fromConfig(string $uid, array $row): Profile
    {
        return new Profile([
            'uid' => $uid,
            // The handle is the config key's sibling rather than the key itself, so a rename does not
            // orphan the profile's history.
            'handle' => (string)($row['handle'] ?? $uid),
            'name' => (string)($row['name'] ?? ''),
            'description' => $row['description'] ?? null,
            'isDefault' => (bool)($row['isDefault'] ?? false),
            'rules' => is_array($row['rules'] ?? null) ? $row['rules'] : [],
            'sections' => is_array($row['sections'] ?? null) ? array_values($row['sections']) : [],
            'siteIds' => is_array($row['siteIds'] ?? null) ? array_map('intval', array_values($row['siteIds'])) : [],
            'excludedFields' => is_array($row['excludedFields'] ?? null) ? array_values($row['excludedFields']) : [],
            'dictionary' => (string)($row['dictionary'] ?? ''),
        ]);
    }

    private function clearOtherDefaults(string $keepUid): void
    {
        foreach ($this->allByUid() as $uid => $profile) {
            if ($uid === $keepUid || !$profile->isDefault) {
                continue;
            }

            Craft::$app->getProjectConfig()->set(
                self::CONFIG_PATH . '.' . $uid . '.isDefault',
                false,
                'Clear previous RedPen default profile',
            );
        }
    }

    private function sectionHandle(ElementInterface $element): ?string
    {
        if (!$element instanceof Entry) {
            return null;
        }

        try {
            return $element->getSection()?->handle;
        } catch (Throwable) {
            return null;
        }
    }

    public function reset(): void
    {
        $this->profiles = null;
    }
}
