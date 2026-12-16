<?php

namespace justinholtweb\redpen\services;

use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\helpers\Db;
use justinholtweb\redpen\Log;
use justinholtweb\redpen\migrations\Install;
use justinholtweb\redpen\models\Issue;
use justinholtweb\redpen\models\Profile;
use justinholtweb\redpen\models\ReviewResult;
use justinholtweb\redpen\models\Settings;
use justinholtweb\redpen\Plugin;
use justinholtweb\redpen\text\Fragment;
use justinholtweb\redpen\text\Words;
use Throwable;

/**
 * Reviews content: extract fragments, run the enabled backends, filter dismissals, sort, return.
 *
 * The one entry point everything else uses — the panel, save-time validation, the audit job and the
 * console command all come through here, so they cannot disagree about what an entry's issues are.
 */
class Review extends Component
{
    /**
     * Reviews an element against the profile that applies to it.
     */
    public function reviewElement(ElementInterface $element, ?Profile $profile = null): ReviewResult
    {
        $profile ??= Plugin::getInstance()->profiles->forElement($element);
        $fragments = Plugin::getInstance()->extractors->forElement($element);

        return $this->reviewFragments($fragments, $profile, $element);
    }

    /**
     * Reviews a set of fragments.
     *
     * @param Fragment[] $fragments
     */
    public function reviewFragments(array $fragments, Profile $profile, ?ElementInterface $element = null): ReviewResult
    {
        $started = microtime(true);
        $fragments = $this->prepare($fragments);
        $issues = [];
        $failures = [];

        foreach (Plugin::getInstance()->checkers->enabled() as $checker) {
            try {
                foreach ($checker->check($fragments, $profile) as $issue) {
                    $issues[] = $issue;
                }
            } catch (Throwable $e) {
                // A network backend that times out must not lose the rule engine's findings, which
                // have already been collected by this point.
                $failures[$checker->handle()] = $e->getMessage();

                Log::warning(sprintf('Backend %s failed: %s', $checker->handle(), $e->getMessage()));
            }
        }

        $issues = $this->deduplicate($issues);

        if ($element !== null) {
            $issues = $this->removeDismissed($issues, $element);
        }

        $issues = $this->sort($issues);

        return new ReviewResult(
            issues: $issues,
            fragmentCount: count($fragments),
            durationMs: (int)round((microtime(true) - $started) * 1000),
            backendFailures: $failures,
            wordCount: $this->wordCount($fragments),
        );
    }

    /**
     * Total words across the reviewed fragments, which is what the health score is scaled against.
     *
     * @param Fragment[] $fragments
     */
    private function wordCount(array $fragments): int
    {
        $total = 0;

        foreach ($fragments as $fragment) {
            $total += count(Words::split($fragment->text()));
        }

        return $total;
    }

    /**
     * Drops empty fragments and truncates any that are too long for a network backend.
     *
     * @param Fragment[] $fragments
     * @return Fragment[]
     */
    private function prepare(array $fragments): array
    {
        /** @var Settings $settings */
        $settings = Plugin::getInstance()->getSettings();
        $max = $settings->maxFragmentLength;
        $prepared = [];

        foreach ($fragments as $fragment) {
            if ($fragment->isEmpty()) {
                continue;
            }

            if ($max > 0 && strlen($fragment->source) > $max) {
                // Truncating loses findings past the cut, which is better than a backend rejecting the
                // request outright and losing all of them. The rule engine is unaffected either way.
                $prepared[] = $fragment->withSource(substr($fragment->source, 0, $max));
                continue;
            }

            $prepared[] = $fragment;
        }

        return $prepared;
    }

    /**
     * Collapses issues that different backends both found.
     *
     * The rule engine and LanguageTool overlap — both object to a repeated word — and reporting the
     * same span twice makes the panel look broken. Same field, same span, same category is one issue.
     *
     * @param Issue[] $issues
     * @return Issue[]
     */
    private function deduplicate(array $issues): array
    {
        $seen = [];
        $unique = [];

        foreach ($issues as $issue) {
            $key = implode('|', [
                $issue->path(),
                $issue->category,
                $issue->offset,
                $issue->length,
            ]);

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $unique[] = $issue;
        }

        return $unique;
    }

    /**
     * Removes issues an editor has already dismissed for this element.
     *
     * @param Issue[] $issues
     * @return Issue[]
     */
    private function removeDismissed(array $issues, ElementInterface $element): array
    {
        if ($issues === [] || $this->dismissalElementId($element) === null) {
            return $issues;
        }

        $dismissed = $this->dismissedHashes($element);

        if ($dismissed === []) {
            return $issues;
        }

        return array_values(array_filter(
            $issues,
            fn(Issue $issue) => !isset($dismissed[$issue->textHash()]),
        ));
    }

    /**
     * @return array<string, true>
     */
    private function dismissedHashes(ElementInterface $element): array
    {
        try {
            $hashes = (new Query())
                ->select(['textHash'])
                ->from([Install::TABLE_IGNORES])
                ->where([
                    'elementId' => $this->dismissalElementId($element),
                    'siteId' => $element->siteId,
                ])
                ->column();
        } catch (Throwable) {
            // Reviewing before the migration has run should degrade to "nothing dismissed", not fail.
            return [];
        }

        return array_fill_keys($hashes, true);
    }

    /**
     * Most serious first, then by position, so the panel reads top-down like the page does.
     *
     * @param Issue[] $issues
     * @return Issue[]
     */
    private function sort(array $issues): array
    {
        usort($issues, function(Issue $a, Issue $b) {
            $bySeverity = Issue::severityRank($b->severity) <=> Issue::severityRank($a->severity);

            if ($bySeverity !== 0) {
                return $bySeverity;
            }

            return [$a->path(), $a->offset] <=> [$b->path(), $b->offset];
        });

        return $issues;
    }

    /**
     * The element id dismissals are stored under.
     *
     * Drafts get their own element ids, and the panel checks whichever draft is being edited. Keying by
     * the canonical entry keeps a dismissal in force across drafts and after a draft is applied.
     */
    private function dismissalElementId(ElementInterface $element): ?int
    {
        return $element->getCanonicalId();
    }

    /**
     * Records an editor's dismissal of one issue.
     */
    public function dismiss(ElementInterface $element, string $ruleId, string $textHash, ?string $note = null): bool
    {
        if ($this->dismissalElementId($element) === null) {
            return false;
        }

        try {
            Db::upsert(Install::TABLE_IGNORES, [
                'elementId' => $this->dismissalElementId($element),
                'siteId' => $element->siteId,
                'ruleId' => $ruleId,
                'textHash' => $textHash,
                'note' => $note,
                'creatorId' => Craft::$app->getUser()->getId(),
            ]);

            return true;
        } catch (Throwable $e) {
            Log::warning('Could not record dismissal: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Restores a dismissed issue.
     */
    public function undismiss(ElementInterface $element, string $textHash): bool
    {
        if ($this->dismissalElementId($element) === null) {
            return false;
        }

        try {
            Db::delete(Install::TABLE_IGNORES, [
                'elementId' => $this->dismissalElementId($element),
                'siteId' => $element->siteId,
                'textHash' => $textHash,
            ]);

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
