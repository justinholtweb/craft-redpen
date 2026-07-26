<?php

namespace justinholtweb\redpen\services;

use craft\base\Component;
use justinholtweb\redpen\events\RegisterRulesEvent;
use justinholtweb\redpen\rules\accessibility\ImageAltRule;
use justinholtweb\redpen\rules\accessibility\LinkTextRule;
use justinholtweb\redpen\rules\grammar\RepeatedWordsRule;
use justinholtweb\redpen\rules\inclusivity\InclusiveTermsRule;
use justinholtweb\redpen\rules\readability\GradeLevelRule;
use justinholtweb\redpen\rules\RuleInterface;
use justinholtweb\redpen\rules\structure\HeadingHierarchyRule;
use justinholtweb\redpen\rules\style\PassiveVoiceRule;
use justinholtweb\redpen\rules\style\SentenceLengthRule;
use justinholtweb\redpen\rules\style\WeaselWordsRule;
use justinholtweb\redpen\rules\terminology\BannedTermsRule;
use justinholtweb\redpen\rules\terminology\BrandCapitalizationRule;
use justinholtweb\redpen\rules\typography\SpacingRule;

/**
 * The rule library.
 *
 * Rules are held as singletons — they carry no per-check state, which is what makes that safe — and
 * the set is extensible by event so a site can add its own without forking the plugin.
 */
class Rules extends Component
{
    /**
     * @event RegisterRulesEvent Fired when the rule library is assembled.
     */
    public const EVENT_REGISTER_RULES = 'registerRules';

    /**
     * Rules that ship with the plugin, in the order they appear in the CP.
     */
    private const BUILT_IN = [
        BannedTermsRule::class,
        BrandCapitalizationRule::class,
        RepeatedWordsRule::class,
        LinkTextRule::class,
        ImageAltRule::class,
        HeadingHierarchyRule::class,
        SpacingRule::class,
        InclusiveTermsRule::class,
        WeaselWordsRule::class,
        PassiveVoiceRule::class,
        SentenceLengthRule::class,
        GradeLevelRule::class,
    ];

    /** @var array<string, RuleInterface>|null */
    private ?array $rules = null;

    /**
     * Every registered rule, keyed by id.
     *
     * @return array<string, RuleInterface>
     */
    public function all(): array
    {
        if ($this->rules !== null) {
            return $this->rules;
        }

        $instances = [];

        foreach (self::BUILT_IN as $class) {
            $instances[] = new $class();
        }

        $event = new RegisterRulesEvent(['rules' => $instances]);
        $this->trigger(self::EVENT_REGISTER_RULES, $event);

        $keyed = [];

        foreach ($event->rules as $rule) {
            if (!$rule instanceof RuleInterface) {
                continue;
            }

            // Last registration of an id wins, so a site can replace a built-in rule outright.
            $keyed[$rule->id()] = $rule;
        }

        return $this->rules = $keyed;
    }

    public function get(string $id): ?RuleInterface
    {
        return $this->all()[$id] ?? null;
    }

    public function has(string $id): bool
    {
        return isset($this->all()[$id]);
    }

    /**
     * Rules grouped by category, for the rules list and profile editor.
     *
     * @return array<string, array<string, RuleInterface>>
     */
    public function byCategory(): array
    {
        $grouped = [];

        foreach ($this->all() as $id => $rule) {
            $grouped[$rule->category()][$id] = $rule;
        }

        ksort($grouped);

        return $grouped;
    }

    /**
     * The defaults a profile inherits when it has not been configured.
     *
     * @return array<string, array{enabled: bool, severity: string, options: array<string, mixed>}>
     */
    public function defaults(): array
    {
        $defaults = [];

        foreach ($this->all() as $id => $rule) {
            $options = [];

            foreach ($rule->options() as $handle => $definition) {
                $options[$handle] = $definition['default'] ?? null;
            }

            $defaults[$id] = [
                'enabled' => $rule->enabledByDefault(),
                'severity' => $rule->defaultSeverity(),
                'options' => $options,
            ];
        }

        return $defaults;
    }

    /**
     * Clears the memoised set. Used by tests and after a rule is registered late.
     */
    public function reset(): void
    {
        $this->rules = null;
    }
}
