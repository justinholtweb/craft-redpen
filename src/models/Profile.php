<?php

namespace justinholtweb\redpen\models;

use craft\base\Model;
use craft\helpers\StringHelper;
use justinholtweb\redpen\Plugin;
use justinholtweb\redpen\rules\RuleInterface;

/**
 * A named house style: which rules run, at what severity, with what options.
 *
 * Profiles live in project config, so a style guide moves between environments with the rest of the
 * site's configuration rather than being re-entered by hand in production.
 */
class Profile extends Model
{
    public ?int $id = null;
    public string $name = '';
    public string $handle = '';
    public ?string $description = null;
    public string $uid = '';

    /**
     * @var bool Whether this profile applies where nothing more specific is assigned.
     */
    public bool $isDefault = false;

    /**
     * Per-rule configuration, keyed by rule id. Rules absent here fall back to their own defaults.
     *
     * Each entry is expected to look like `{enabled: bool, severity: string, options: array}`, but the
     * type stays loose on purpose: this is read straight out of project config, which a human may have
     * hand-edited. The accessors below validate each value rather than trusting the shape.
     *
     * @var array<string, mixed>
     */
    public array $rules = [];

    /**
     * @var string[] Section handles this profile applies to. Empty means "not scoped by section".
     */
    public array $sections = [];

    /**
     * @var int[] Site ids this profile applies to. Empty means all sites.
     */
    public array $siteIds = [];

    /**
     * @var string[] Field handles to skip entirely, whatever the rules say.
     */
    public array $excludedFields = [];

    /**
     * @var string Words to treat as correctly spelled, one per line. Used by the network backends.
     */
    public string $dictionary = '';

    /**
     * The list key for the custom dictionary in `$liveLists`.
     */
    public const DICTIONARY_LIST = 'dictionary';

    /**
     * @var array<string, string> Lists editors maintain in the database, keyed by list key (see
     * `ruleListKey()` and `DICTIONARY_LIST`). Not part of project config: these are added to the
     * project-config lists at read time, so production can change them while the profile itself stays
     * locked.
     */
    public array $liveLists = [];

    public function defineRules(): array
    {
        return [
            [['name', 'handle'], 'required'],
            [['name', 'handle', 'description', 'dictionary'], 'string'],
            [['handle'], 'match', 'pattern' => '/^[a-zA-Z][a-zA-Z0-9_\-]*$/', 'message' => 'Handles must start with a letter and contain only letters, numbers, hyphens and underscores.'],
            [['isDefault'], 'boolean'],
            [['rules', 'sections', 'siteIds', 'excludedFields'], 'safe'],
        ];
    }

    /**
     * Whether a rule is on in this profile.
     */
    public function isRuleEnabled(RuleInterface $rule): bool
    {
        return (bool)($this->configFor($rule)['enabled'] ?? $rule->enabledByDefault());
    }

    /**
     * This profile's stored configuration for one rule, as an array whatever project config holds.
     *
     * @return array<string, mixed>
     */
    private function configFor(RuleInterface $rule): array
    {
        $config = $this->rules[$rule->id()] ?? null;

        return is_array($config) ? $config : [];
    }

    /**
     * The severity a rule reports at under this profile.
     */
    public function severityFor(RuleInterface $rule): string
    {
        $severity = $this->configFor($rule)['severity'] ?? null;

        if (!is_string($severity) || !in_array($severity, Issue::SEVERITIES, true)) {
            return $rule->defaultSeverity();
        }

        // Blocking a save is a Pro capability. In Lite an `error` still reports, just never blocks —
        // downgrading it here instead would hide the finding rather than soften it.
        return $severity;
    }

    /**
     * The options a rule runs with under this profile.
     *
     * @return array<string, mixed>
     */
    public function optionsFor(RuleInterface $rule): array
    {
        $configured = $this->configFor($rule)['options'] ?? [];
        $options = is_array($configured) ? $configured : [];

        foreach ($rule->options() as $handle => $definition) {
            if (!($definition['liveList'] ?? false)) {
                continue;
            }

            $live = $this->liveLists[self::ruleListKey($rule->id(), (string)$handle)] ?? '';

            if (trim($live) === '') {
                continue;
            }

            // Live lines go after the project-config ones, so when both name the same term the
            // editors' version wins: they are the ones keeping the list current.
            $base = self::listToText($options[$handle] ?? ($definition['default'] ?? ''));
            $options[$handle] = trim($base) === '' ? $live : $base . "\n" . $live;
        }

        return $options;
    }

    /**
     * The `$liveLists` key for one of a rule's live-list options.
     */
    public static function ruleListKey(string $ruleId, string $optionHandle): string
    {
        return 'rule:' . $ruleId . '.' . $optionHandle;
    }

    /**
     * A stored list option as newline-separated text.
     *
     * The editor writes text, but a hand-edited project config may hold a `term => replacement` map
     * instead, which the phrase rules also accept. Flatten it so a live list can be appended.
     */
    private static function listToText(mixed $value): string
    {
        if (!is_array($value)) {
            return is_scalar($value) ? (string)$value : '';
        }

        $lines = [];

        foreach ($value as $term => $replacement) {
            if (is_array($replacement)) {
                $replacement = implode('|', array_map('strval', $replacement));
            }

            $replacement = trim((string)$replacement);
            $lines[] = $replacement === '' ? (string)$term : $term . ' => ' . $replacement;
        }

        return implode("\n", $lines);
    }

    /**
     * Whether a field should be checked at all under this profile.
     */
    public function includesField(string $fieldHandle): bool
    {
        return !in_array($fieldHandle, $this->excludedFields, true);
    }

    /**
     * The rules this profile actually runs, in library order.
     *
     * @return RuleInterface[]
     */
    public function activeRules(): array
    {
        $active = [];

        foreach (Plugin::getInstance()->rules->all() as $rule) {
            if ($this->isRuleEnabled($rule)) {
                $active[] = $rule;
            }
        }

        return $active;
    }

    /**
     * Custom dictionary words as a list.
     *
     * @return string[]
     */
    public function dictionaryWords(): array
    {
        $source = $this->dictionary . "\n" . ($this->liveLists[self::DICTIONARY_LIST] ?? '');

        if (trim($source) === '') {
            return [];
        }

        $words = preg_split('/[\r\n,]+/', $source) ?: [];

        return array_values(array_unique(array_filter(array_map('trim', $words))));
    }

    /**
     * Shape written to project config.
     *
     * @return array<string, mixed>
     */
    public function toProjectConfig(): array
    {
        return [
            // Stored alongside the uid rather than used as the config key, so renaming a profile does
            // not delete and recreate it — and so `fromConfig()` has a handle to read back.
            'handle' => $this->handle,
            'name' => $this->name,
            'description' => $this->description,
            'isDefault' => $this->isDefault,
            'rules' => $this->rules,
            'sections' => $this->sections,
            'siteIds' => $this->siteIds,
            'excludedFields' => $this->excludedFields,
            'dictionary' => $this->dictionary,
        ];
    }

    /**
     * A profile with every rule at its library default — what a site gets before configuring anything.
     */
    public static function createDefault(): self
    {
        $profile = new self([
            'name' => 'Default',
            'handle' => 'default',
            'isDefault' => true,
            'uid' => StringHelper::UUID(),
        ]);

        $profile->rules = Plugin::getInstance()->rules->defaults();

        return $profile;
    }
}
