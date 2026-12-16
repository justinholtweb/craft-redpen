<?php

namespace justinholtweb\redpen\rules;

use justinholtweb\redpen\models\Issue;
use justinholtweb\redpen\text\Fragment;

/**
 * One check that can be run against a piece of text.
 *
 * Rules are pure: given a fragment and options, they return issues. They touch no database, no
 * settings and no Craft services, which is what makes the library testable without an application.
 */
interface RuleInterface
{
    /**
     * Stable identifier, `category.slug` — e.g. `style.passive-voice`.
     *
     * This is persisted in profiles, dismissals and audit rows, so it must not change once shipped.
     */
    public function id(): string;

    /**
     * Short human-readable name, shown in the rules list and profile editor.
     */
    public function label(): string;

    /**
     * A sentence explaining what the rule looks for and why it matters.
     */
    public function description(): string;

    /**
     * One of the `Issue::CATEGORY_*` constants.
     */
    public function category(): string;

    /**
     * Severity used when a profile does not override it.
     */
    public function defaultSeverity(): string;

    /**
     * Whether the rule is on in a profile that has not been configured.
     *
     * Rules that are matters of taste — Oxford commas, sentence length — ship off, so a fresh install
     * is useful rather than noisy.
     */
    public function enabledByDefault(): bool;

    /**
     * Whether the rule only makes sense on running prose.
     *
     * True here means the rule is skipped for slugs, codes, labels and other non-prose fields.
     */
    public function prosePartOnly(): bool;

    /**
     * Whether this rule's offsets refer to the raw source value rather than the plain-text rendering.
     *
     * True for rules that inspect markup or whitespace — the plain-text pass strips tags and collapses
     * runs of whitespace, so a rule checking either has to work on the source and report offsets there.
     * The engine skips offset mapping for these.
     */
    public function worksInSourceSpace(): bool;

    /**
     * The options this rule accepts, as `handle => ['type' => ..., 'label' => ..., 'default' => ...]`.
     *
     * Drives the profile editor UI and the defaults merged into `check()`.
     *
     * A `multiline` option may also set `'liveList' => true`. Its project-config value then becomes the
     * base list, and lines editors add on the profile's Term lists page (stored in the database, so
     * they can be changed on production) are appended to it before `check()` runs.
     *
     * @return array<string, array<string, mixed>>
     */
    public function options(): array;

    /**
     * Runs the check.
     *
     * @param array<string, mixed> $options Merged profile options for this rule.
     * @return Issue[] Issues with plain-text offsets. The engine binds them to the fragment.
     */
    public function check(Fragment $fragment, array $options = []): array;
}
