<?php

namespace justinholtweb\redpen\rules;

use Craft;
use justinholtweb\redpen\models\Issue;
use justinholtweb\redpen\text\Fragment;
use justinholtweb\redpen\text\HtmlText;

/**
 * Shared plumbing for rules: defaults, option merging, and issue construction.
 */
abstract class BaseRule implements RuleInterface
{
    public function description(): string
    {
        return '';
    }

    public function defaultSeverity(): string
    {
        return Issue::SEVERITY_WARNING;
    }

    public function enabledByDefault(): bool
    {
        return true;
    }

    public function prosePartOnly(): bool
    {
        return true;
    }

    public function options(): array
    {
        return [];
    }

    /**
     * Merges caller-supplied options over this rule's declared defaults.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    protected function resolveOptions(array $options): array
    {
        $defaults = [];

        foreach ($this->options() as $handle => $definition) {
            $defaults[$handle] = $definition['default'] ?? null;
        }

        // Only known options survive, so a stale profile entry can't inject surprises into a rule.
        return array_merge($defaults, array_intersect_key($options, $defaults));
    }

    /**
     * Builds an issue attributed to this rule.
     *
     * @param string[] $suggestions
     */
    protected function issue(
        string $message,
        int $offset = 0,
        int $length = 0,
        array $suggestions = [],
        ?string $replacement = null,
        ?string $severity = null,
    ): Issue {
        return new Issue(
            ruleId: $this->id(),
            category: $this->category(),
            severity: $severity ?? $this->defaultSeverity(),
            message: $message,
            offset: $offset,
            length: $length,
            suggestions: $suggestions,
            replacement: $replacement,
            sourceSpace: $this->worksInSourceSpace(),
        );
    }

    /**
     * Rules default to working on the plain-text rendering.
     */
    public function worksInSourceSpace(): bool
    {
        return false;
    }

    /**
     * The text this rule should examine, chosen by the space it works in.
     */
    protected function subject(Fragment $fragment): string
    {
        return $this->worksInSourceSpace() ? $fragment->source : $fragment->text();
    }

    /**
     * Markup spans to ignore when working in source space on a rich-text value.
     *
     * Empty for plain-text fields, where there is no markup to avoid.
     *
     * @return array<int, array{0: int, 1: int}>
     */
    protected function markupRanges(Fragment $fragment): array
    {
        if (!$this->worksInSourceSpace() || $fragment->format !== Fragment::FORMAT_HTML) {
            return [];
        }

        return HtmlText::markupRanges($fragment->source);
    }

    /**
     * Translates a message through the `redpen` category.
     *
     * Falls back to plain placeholder substitution when there is no application — which is how the
     * rule library stays testable without booting Craft.
     *
     * @param array<string, mixed> $params
     */
    protected function t(string $message, array $params = []): string
    {
        if (class_exists(Craft::class) && Craft::$app !== null) {
            return Craft::t('redpen', $message, $params);
        }

        $replacements = [];

        foreach ($params as $key => $value) {
            $replacements['{' . $key . '}'] = (string)$value;
        }

        return strtr($message, $replacements);
    }

    /**
     * Whether this rule should run against a given fragment at all.
     */
    public function appliesTo(Fragment $fragment): bool
    {
        if ($fragment->isEmpty()) {
            return false;
        }

        return !$this->prosePartOnly() || $fragment->prose;
    }
}
