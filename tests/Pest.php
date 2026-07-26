<?php

declare(strict_types=1);

use justinholtweb\redpen\text\Fragment;

/*
 |--------------------------------------------------------------------------
 | Suites
 |--------------------------------------------------------------------------
 |
 | Unit — plain PHP, no Craft application.
 |
 */

uses()->group('unit')->in('Unit');

/*
 |--------------------------------------------------------------------------
 | Helpers
 |--------------------------------------------------------------------------
 */

/**
 * A plain-text fragment.
 */
function plain(string $source, bool $prose = true): Fragment
{
    return new Fragment(
        source: $source,
        format: Fragment::FORMAT_PLAIN,
        fieldHandle: 'body',
        label: 'Body',
        blockPath: 'body',
        siteId: 1,
        prose: $prose,
    );
}

/**
 * A rich-text fragment.
 */
function html(string $source): Fragment
{
    return new Fragment(
        source: $source,
        format: Fragment::FORMAT_HTML,
        fieldHandle: 'body',
        label: 'Body',
        blockPath: 'body',
        siteId: 1,
    );
}

/**
 * Runs a rule and binds each issue to the fragment, as the engine would.
 *
 * @param array<string, mixed> $options
 * @return \justinholtweb\redpen\models\Issue[]
 */
function runRule(object $rule, Fragment $fragment, array $options = []): array
{
    return array_map(
        fn($issue) => $issue->withFragment($fragment),
        $rule->check($fragment, $options),
    );
}

/**
 * The text each issue flagged.
 *
 * @param \justinholtweb\redpen\models\Issue[] $issues
 * @return string[]
 */
function flagged(array $issues): array
{
    return array_map(fn($issue) => $issue->flaggedText(), $issues);
}
