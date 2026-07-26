<?php

namespace justinholtweb\redpen\models;

use justinholtweb\redpen\text\Fragment;

/**
 * One thing RedPen wants to tell an editor about.
 *
 * Offsets are always in *plain-text* space, because that is what rules work in. The source-space
 * equivalents are resolved lazily through the originating fragment's offset map, so a rule never has
 * to think about markup.
 */
class Issue
{
    public const SEVERITY_NOTICE = 'notice';
    public const SEVERITY_WARNING = 'warning';
    public const SEVERITY_ERROR = 'error';

    public const CATEGORY_SPELLING = 'spelling';
    public const CATEGORY_GRAMMAR = 'grammar';
    public const CATEGORY_STYLE = 'style';
    public const CATEGORY_TERMINOLOGY = 'terminology';
    public const CATEGORY_STRUCTURE = 'structure';
    public const CATEGORY_ACCESSIBILITY = 'accessibility';
    public const CATEGORY_TYPOGRAPHY = 'typography';
    public const CATEGORY_READABILITY = 'readability';
    public const CATEGORY_INCLUSIVITY = 'inclusivity';

    /**
     * Severities from least to most serious. Order matters for sorting and for deciding whether a
     * save is blocked.
     */
    public const SEVERITIES = [
        self::SEVERITY_NOTICE,
        self::SEVERITY_WARNING,
        self::SEVERITY_ERROR,
    ];

    /**
     * @param string $ruleId The rule that raised this, e.g. `style.passive-voice`.
     * @param string[] $suggestions Alternatives to offer. Presentation only.
     * @param string|null $replacement An exact replacement for the flagged span, when the fix is
     *                                 unambiguous. Only set this when it truly is — it drives the
     *                                 one-click apply, and a wrong replacement silently mangles copy.
     * @param bool $sourceSpace Whether `$offset` already refers to the source value rather than the
     *                          plain-text rendering. Typography rules work in source space, because
     *                          the plain-text pass collapses the very whitespace they check.
     */
    public function __construct(
        public readonly string $ruleId,
        public readonly string $category,
        public readonly string $severity,
        public readonly string $message,
        public readonly int $offset = 0,
        public readonly int $length = 0,
        public readonly array $suggestions = [],
        public readonly ?string $replacement = null,
        public readonly ?Fragment $fragment = null,
        public readonly ?string $excerpt = null,
        public readonly bool $sourceSpace = false,
    ) {
    }

    /**
     * Attaches this issue to the fragment it was found in.
     *
     * Rules construct issues without knowing their fragment — the engine binds them afterwards, which
     * keeps rule code to one argument and makes rules trivially testable.
     */
    public function withFragment(Fragment $fragment): self
    {
        return new self(
            ruleId: $this->ruleId,
            category: $this->category,
            severity: $this->severity,
            message: $this->message,
            offset: $this->offset,
            length: $this->length,
            suggestions: $this->suggestions,
            replacement: $this->replacement,
            fragment: $fragment,
            excerpt: $this->excerpt ?? $this->buildExcerpt($fragment),
            sourceSpace: $this->sourceSpace,
        );
    }

    /**
     * A window of text around the flagged span, taken from whichever space the offsets are in.
     */
    private function buildExcerpt(Fragment $fragment): string
    {
        if (!$this->sourceSpace) {
            return $fragment->plain()->excerpt($this->offset, $this->length);
        }

        // Source-space offsets index the raw value, which may be markup — so excerpt from it directly
        // and strip tags for display rather than routing through the plain-text map.
        $window = substr($fragment->source, max(0, $this->offset - 40), $this->length + 80);

        return trim(preg_replace('/\s+/', ' ', strip_tags($window)) ?? '');
    }

    /**
     * The same issue at a different severity, as a profile may override it.
     */
    public function withSeverity(string $severity): self
    {
        return new self(
            ruleId: $this->ruleId,
            category: $this->category,
            severity: $severity,
            message: $this->message,
            offset: $this->offset,
            length: $this->length,
            suggestions: $this->suggestions,
            replacement: $this->replacement,
            fragment: $this->fragment,
            excerpt: $this->excerpt,
            sourceSpace: $this->sourceSpace,
        );
    }

    /**
     * The flagged text itself, read from whichever space the offsets are in.
     */
    public function flaggedText(): string
    {
        if ($this->fragment === null || $this->length === 0) {
            return '';
        }

        $haystack = $this->sourceSpace ? $this->fragment->source : $this->fragment->text();

        return substr($haystack, $this->offset, $this->length);
    }

    /**
     * Where this issue lives in the *source* value, for highlighting in the editor.
     *
     * @return array{0: int, 1: int} `[sourceStart, sourceLength]`
     */
    public function sourceRange(): array
    {
        // Already there — mapping again would translate the offsets a second time.
        if ($this->sourceSpace || $this->fragment === null) {
            return [$this->offset, $this->length];
        }

        return $this->fragment->plain()->toSourceRange($this->offset, $this->length);
    }

    /**
     * Identity for dismissals: the rule plus the exact text it objected to.
     *
     * Hashing the text rather than the position means a dismissal survives edits elsewhere in the
     * field, but comes back if the flagged phrase itself returns.
     */
    public function textHash(): string
    {
        return sha1($this->ruleId . '|' . $this->flaggedText());
    }

    public function fieldHandle(): string
    {
        return $this->fragment?->fieldHandle ?? '';
    }

    public function path(): string
    {
        return $this->fragment?->path() ?? '';
    }

    /**
     * Numeric rank of a severity, for sorting and threshold comparisons.
     */
    public static function severityRank(string $severity): int
    {
        $rank = array_search($severity, self::SEVERITIES, true);
        return $rank === false ? 0 : $rank;
    }

    public function isAtLeast(string $severity): bool
    {
        return self::severityRank($this->severity) >= self::severityRank($severity);
    }

    /**
     * Shape sent to the review panel and stored in audit rows.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        [$sourceStart, $sourceLength] = $this->sourceRange();

        return [
            'ruleId' => $this->ruleId,
            'category' => $this->category,
            'severity' => $this->severity,
            'message' => $this->message,
            'offset' => $this->offset,
            'length' => $this->length,
            'sourceOffset' => $sourceStart,
            'sourceLength' => $sourceLength,
            'excerpt' => $this->excerpt,
            'flagged' => $this->flaggedText(),
            'suggestions' => $this->suggestions,
            'replacement' => $this->replacement,
            'fieldHandle' => $this->fieldHandle(),
            'path' => $this->path(),
            'label' => $this->fragment?->label ?? '',
            'textHash' => $this->textHash(),
        ];
    }
}
