<?php

namespace justinholtweb\redpen\checkers;

use Craft;
use justinholtweb\redpen\models\Issue;
use justinholtweb\redpen\models\Profile;
use justinholtweb\redpen\models\Settings;
use justinholtweb\redpen\Plugin;
use justinholtweb\redpen\rules\RuleInterface;
use justinholtweb\redpen\text\Fragment;
use Throwable;

/**
 * Runs the local rule library. Always available, in both editions, with no network and no cost.
 *
 * This is the default backend and the one that defines the product; the others are additions on top.
 */
class RuleEngineChecker implements CheckerInterface
{
    /**
     * @param RuleInterface[]|null $rules Overrides the library. Tests pass an explicit set; production
     *                                    leaves it null so the registry (and its event) is used.
     */
    public function __construct(
        private readonly ?array $rules = null,
    ) {
    }

    public function handle(): string
    {
        return Settings::BACKEND_RULES;
    }

    public function label(): string
    {
        return 'Style rules';
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function unavailableReason(): ?string
    {
        return null;
    }

    public function check(array $fragments, Profile $profile): array
    {
        $issues = [];

        foreach ($fragments as $fragment) {
            if (!$profile->includesField($fragment->fieldHandle)) {
                continue;
            }

            foreach ($this->rulesFor($profile) as $rule) {
                if (!$this->applies($rule, $fragment)) {
                    continue;
                }

                foreach ($this->runRule($rule, $fragment, $profile) as $issue) {
                    $issues[] = $issue
                        ->withSeverity($profile->severityFor($rule))
                        ->withFragment($fragment);
                }
            }
        }

        return $issues;
    }

    /**
     * Runs one rule, containing any failure to that rule.
     *
     * A rule that throws — a bad regex in a site's own term list, a third-party rule with a bug —
     * must not take down the whole review. The editor gets the other rules' findings and the failure
     * goes to the log.
     *
     * @return Issue[]
     */
    private function runRule(RuleInterface $rule, Fragment $fragment, Profile $profile): array
    {
        try {
            return $rule->check($fragment, $profile->optionsFor($rule));
        } catch (Throwable $e) {
            Craft::warning(
                sprintf('Rule %s failed on %s: %s', $rule->id(), $fragment->path(), $e->getMessage()),
                Plugin::LOG_CATEGORY,
            );

            return [];
        }
    }

    /**
     * @return RuleInterface[]
     */
    private function rulesFor(Profile $profile): array
    {
        if ($this->rules !== null) {
            return $this->rules;
        }

        return $profile->activeRules();
    }

    private function applies(RuleInterface $rule, Fragment $fragment): bool
    {
        if ($fragment->isEmpty()) {
            return false;
        }

        return !$rule->prosePartOnly() || $fragment->prose;
    }
}
