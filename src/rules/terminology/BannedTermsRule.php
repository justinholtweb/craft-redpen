<?php

namespace justinholtweb\redpen\rules\terminology;

use justinholtweb\redpen\models\Issue;
use justinholtweb\redpen\rules\PhraseRule;

/**
 * Flags terms the organisation has decided not to use, and suggests the approved alternative.
 *
 * This is the rule most sites will actually configure, and the reason RedPen exists: a style guide
 * that lives in a Google Doc gets ignored, and one that runs on save does not. It ships with no
 * terms at all — an empty list is correct here, because one organisation's banned term is another's
 * product name.
 */
class BannedTermsRule extends PhraseRule
{
    public function id(): string
    {
        return 'terminology.banned-terms';
    }

    public function label(): string
    {
        return 'Banned and preferred terms';
    }

    public function description(): string
    {
        return 'Flags words your style guide has ruled out and suggests the approved replacement. '
            . 'Write one term per line, as “avoid => prefer”, or a bare term to flag without a suggestion.';
    }

    public function category(): string
    {
        return Issue::CATEGORY_TERMINOLOGY;
    }

    public function options(): array
    {
        return [
            'terms' => [
                'type' => 'multiline',
                // Editors can add to this list on production; see Profile::optionsFor().
                'liveList' => true,
                'label' => 'Terms',
                'instructions' => 'One per line. “utilize => use” suggests a replacement; a bare '
                    . '“synergy” flags it without one. Lines starting with # are ignored.',
                'default' => '',
                'placeholder' => "utilize => use\nleverage => use\nclick here => a descriptive link\nsynergy",
            ],
            'caseSensitive' => [
                'type' => 'boolean',
                'label' => 'Case-sensitive',
                'instructions' => 'Off by default, so “Utilize” is caught alongside “utilize”.',
                'default' => false,
            ],
        ];
    }

    /**
     * A banned term is banned in a title, a button label and a table cell too — this matches words,
     * not sentences, so there is no reason to restrict it to prose.
     */
    public function prosePartOnly(): bool
    {
        return false;
    }

    /**
     * Nothing built in — the whole list is the site's own.
     */
    protected function phrases(): array
    {
        return [];
    }

    protected function extraPhrases(array $options): array
    {
        return self::parseTermList($options['terms'] ?? '');
    }

    /**
     * Case sensitivity is a profile option here, unlike most phrase rules.
     */
    protected function caseSensitive(array $options = []): bool
    {
        return (bool)($this->resolveOptions($options)['caseSensitive'] ?? false);
    }

    protected function messageTemplate(): string
    {
        return '“{phrase}” is on your banned-terms list — use “{suggestion}” instead.';
    }

    protected function bareMessageTemplate(): string
    {
        return '“{phrase}” is on your banned-terms list.';
    }
}
