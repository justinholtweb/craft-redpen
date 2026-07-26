<?php

namespace justinholtweb\redpen\models;

use Craft;
use craft\base\Model;
use craft\behaviors\EnvAttributeParserBehavior;
use justinholtweb\redpen\Plugin;

/**
 * RedPen's plugin settings.
 *
 * Note that nothing here is marked `required`: a `required` rule on any single setting makes
 * `savePluginSettings()` fail wholesale on a fresh install, so no setting can be saved until that
 * one is filled in. Values are validated for correctness only when present.
 */
class Settings extends Model
{
    public const BACKEND_RULES = 'rules';
    public const BACKEND_LANGUAGETOOL = 'languagetool';
    public const BACKEND_LLM = 'llm';

    public const LLM_PROVIDER_ANTHROPIC = 'anthropic';
    public const LLM_PROVIDER_OPENAI = 'openai';

    /**
     * @var string The default language rules are evaluated against.
     */
    public string $language = 'en-US';

    /**
     * @var bool Whether the review panel should check automatically when an entry edit screen opens.
     */
    public bool $checkOnLoad = true;

    /**
     * @var bool Whether issues should be evaluated when an element is saved. Pro only.
     *
     * With this off, RedPen never blocks or warns on save — the panel is advisory only.
     */
    public bool $checkOnSave = false;

    /**
     * @var bool Whether an `error`-severity issue actually blocks the save. Pro only.
     *
     * Off by default even when `checkOnSave` is on: a plugin that starts refusing saves the moment
     * it's installed is a support ticket. Admins opt into that deliberately.
     */
    public bool $blockOnError = false;

    /**
     * @var string[] Which checker backends are enabled, in the order they run.
     */
    public array $backends = [self::BACKEND_RULES];

    /**
     * @var string Base URL of a self-hosted LanguageTool server, e.g. `http://localhost:8010`.
     *
     * Deliberately empty by default. RedPen never falls back to LanguageTool's public API — its
     * terms forbid automated requests, and defaulting to it would break every install at once the
     * first time they enforce that.
     */
    public string $languageToolEndpoint = '';

    /**
     * @var int Seconds to wait on a LanguageTool request before giving up.
     */
    public int $languageToolTimeout = 10;

    /**
     * @var bool Whether to ask LanguageTool for its picky rules as well as its default set.
     *
     * Picky mode adds style, typography and redundancy findings on top of grammar. Off by default —
     * it roughly doubles the findings on ordinary marketing copy, and the extra ones are opinions.
     */
    public bool $languageToolPicky = false;

    /**
     * @var string Which LLM vendor to use for grammar review.
     */
    public string $llmProvider = self::LLM_PROVIDER_ANTHROPIC;

    /**
     * @var string API key for the LLM provider. Env-var friendly, so keys stay out of project config.
     */
    public string $llmApiKey = '';

    /**
     * @var string Model id to call. Empty falls back to the provider's default in LlmChecker.
     */
    public string $llmModel = '';

    /**
     * @var int Maximum characters of a single field sent to a network backend in one request.
     */
    public int $maxFragmentLength = 20000;

    /**
     * @var int How long a check result stays cached, in seconds. 0 disables caching.
     */
    public int $cacheDuration = 300;

    /**
     * @var string Log verbosity for storage/logs/redpen.log. One of: error, warning, info, debug.
     */
    public string $logLevel = 'warning';

    public function behaviors(): array
    {
        return [
            'parser' => [
                'class' => EnvAttributeParserBehavior::class,
                'attributes' => ['languageToolEndpoint', 'llmApiKey', 'llmModel'],
            ],
        ];
    }

    public function defineRules(): array
    {
        return [
            [['language', 'llmProvider', 'logLevel'], 'string'],
            [['logLevel'], 'in', 'range' => ['error', 'warning', 'info', 'debug']],
            [['checkOnLoad', 'checkOnSave', 'blockOnError', 'languageToolPicky'], 'boolean'],
            [['backends'], 'each', 'rule' => ['in', 'range' => [
                self::BACKEND_RULES,
                self::BACKEND_LANGUAGETOOL,
                self::BACKEND_LLM,
            ]]],
            [['llmProvider'], 'in', 'range' => [
                self::LLM_PROVIDER_ANTHROPIC,
                self::LLM_PROVIDER_OPENAI,
            ]],
            [['languageToolTimeout'], 'integer', 'min' => 1, 'max' => 120],
            [['maxFragmentLength'], 'integer', 'min' => 500, 'max' => 200000],
            [['cacheDuration'], 'integer', 'min' => 0],
            [['languageToolEndpoint'], 'validateEndpoint'],
        ];
    }

    /**
     * A LanguageTool endpoint only has to be a URL — and only if one was given at all.
     */
    public function validateEndpoint(string $attribute): void
    {
        $value = trim((string)$this->$attribute);
        if ($value === '') {
            return;
        }

        // Env vars are resolved at read time, so there is nothing to validate here yet.
        if (str_starts_with($value, '$')) {
            return;
        }

        if (!filter_var($value, FILTER_VALIDATE_URL)) {
            $this->addError($attribute, Craft::t('redpen', 'Enter a full URL, e.g. http://localhost:8010'));
        }
    }

    /**
     * The resolved LanguageTool base URL with any trailing slash removed, or null if unset.
     */
    public function getLanguageToolEndpoint(): ?string
    {
        $value = rtrim(trim((string)Craft::parseEnv($this->languageToolEndpoint)), '/');
        return $value !== '' ? $value : null;
    }

    /**
     * The resolved LLM API key, or null if unset.
     */
    public function getLlmApiKey(): ?string
    {
        $value = trim((string)Craft::parseEnv($this->llmApiKey));
        return $value !== '' ? $value : null;
    }

    /**
     * Which backends are both enabled and actually usable in this edition and configuration.
     *
     * @return string[]
     */
    public function getEffectiveBackends(): array
    {
        $backends = array_values(array_unique($this->backends));

        // Network backends are a Pro feature, and useless without their credentials.
        if (!Plugin::getInstance()->isPro()) {
            return array_values(array_intersect($backends, [self::BACKEND_RULES]));
        }

        return array_values(array_filter($backends, fn(string $backend) => match ($backend) {
            self::BACKEND_LANGUAGETOOL => $this->getLanguageToolEndpoint() !== null,
            self::BACKEND_LLM => $this->getLlmApiKey() !== null,
            default => true,
        }));
    }
}
