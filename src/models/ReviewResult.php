<?php

namespace justinholtweb\redpen\models;

/**
 * The outcome of one review.
 *
 * Carries the backend failures alongside the issues rather than throwing on them, so a check whose
 * LLM call timed out still reports the rule engine's findings — and can say honestly that part of the
 * review did not run.
 */
class ReviewResult
{
    /**
     * @param Issue[] $issues
     * @param array<string, string> $backendFailures Backend handle => error message.
     */
    public function __construct(
        public readonly array $issues = [],
        public readonly int $fragmentCount = 0,
        public readonly int $durationMs = 0,
        public readonly array $backendFailures = [],
        public readonly int $wordCount = 0,
    ) {
    }

    public function isClean(): bool
    {
        return $this->issues === [];
    }

    public function count(): int
    {
        return count($this->issues);
    }

    /**
     * How many issues are at a given severity.
     */
    public function countAt(string $severity): int
    {
        return count(array_filter($this->issues, fn(Issue $issue) => $issue->severity === $severity));
    }

    /**
     * Whether anything found would block a save.
     */
    public function hasBlockingIssues(): bool
    {
        foreach ($this->issues as $issue) {
            if ($issue->severity === Issue::SEVERITY_ERROR) {
                return true;
            }
        }

        return false;
    }

    /**
     * Issues grouped by the field path they were found in, preserving sort order.
     *
     * @return array<string, Issue[]>
     */
    public function byPath(): array
    {
        $grouped = [];

        foreach ($this->issues as $issue) {
            $grouped[$issue->path()][] = $issue;
        }

        return $grouped;
    }

    /**
     * @return array<string, Issue[]>
     */
    public function byCategory(): array
    {
        $grouped = [];

        foreach ($this->issues as $issue) {
            $grouped[$issue->category][] = $issue;
        }

        return $grouped;
    }

    /**
     * A 0-100 content-health score.
     *
     * Scaled against word count, not field count: two notices in a 2,000-word feature is clean copy,
     * while the same two in a 40-word promo is most of the text. Scoring on fields would call both the
     * same. The floor keeps very short entries from swinging to zero on one finding.
     *
     * Deliberately blunt — its job is to trend over time in the dashboard widget, not to be a precise
     * measure of anything.
     */
    public function score(): float
    {
        if ($this->issues === []) {
            return 100.0;
        }

        $penalty = ($this->countAt(Issue::SEVERITY_ERROR) * 10)
            + ($this->countAt(Issue::SEVERITY_WARNING) * 4)
            + ($this->countAt(Issue::SEVERITY_NOTICE) * 1);

        // Roughly 15 penalty points tolerated per 100 words before the score bottoms out.
        $allowance = max(20.0, $this->wordCount * 0.15);
        $score = 100 - (($penalty / $allowance) * 100);

        return round(max(0.0, min(100.0, $score)), 2);
    }

    /**
     * Shape sent to the review panel.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'issues' => array_map(fn(Issue $issue) => $issue->toArray(), $this->issues),
            'counts' => [
                'total' => $this->count(),
                Issue::SEVERITY_ERROR => $this->countAt(Issue::SEVERITY_ERROR),
                Issue::SEVERITY_WARNING => $this->countAt(Issue::SEVERITY_WARNING),
                Issue::SEVERITY_NOTICE => $this->countAt(Issue::SEVERITY_NOTICE),
            ],
            'score' => $this->score(),
            'wordCount' => $this->wordCount,
            'fragmentCount' => $this->fragmentCount,
            'durationMs' => $this->durationMs,
            'backendFailures' => $this->backendFailures,
        ];
    }
}
