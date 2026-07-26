<?php

namespace justinholtweb\redpen\rules\grammar;

use justinholtweb\redpen\models\Issue;
use justinholtweb\redpen\rules\BaseRule;
use justinholtweb\redpen\text\Fragment;
use justinholtweb\redpen\text\Words;

/**
 * Flags a word accidentally typed twice — "the the", "and and".
 *
 * One of the very few grammar checks that is both trivial to detect and almost never a false positive,
 * so it ships on at warning. A short allowlist covers the handful of legitimate doublings.
 */
class RepeatedWordsRule extends BaseRule
{
    /**
     * Doublings that are real English.
     */
    private const LEGITIMATE = [
        'had had', 'that that', 'no no', 'very very', 'ha ha', 'blah blah', 'so so', 'bye bye',
        'win win', 'yeah yeah',
    ];

    public function id(): string
    {
        return 'grammar.repeated-words';
    }

    public function label(): string
    {
        return 'Repeated words';
    }

    public function description(): string
    {
        return 'Finds a word typed twice in a row — the single most common editing slip, and invisible '
            . 'when you proofread your own copy.';
    }

    public function category(): string
    {
        return Issue::CATEGORY_GRAMMAR;
    }

    /**
     * A doubled word is a typo wherever it appears, prose or not.
     */
    public function prosePartOnly(): bool
    {
        return false;
    }

    public function check(Fragment $fragment, array $options = []): array
    {
        $text = $fragment->text();
        $words = Words::split($text);
        $issues = [];

        for ($i = 1; $i < count($words); $i++) {
            $previous = $words[$i - 1];
            $current = $words[$i];

            if ($previous->lower() !== $current->lower()) {
                continue;
            }

            // Only adjacent words count. Anything but whitespace between them — punctuation, a tag
            // boundary, a list break — means these are two separate uses.
            $between = substr($text, $previous->offset + $previous->length(), $current->offset - ($previous->offset + $previous->length()));

            if (trim($between) !== '' || str_contains($between, "\n")) {
                continue;
            }

            $pair = $previous->lower() . ' ' . $current->lower();

            if (in_array($pair, self::LEGITIMATE, true)) {
                continue;
            }

            $length = $current->offset + $current->length() - $previous->offset;

            $issues[] = $this->issue(
                message: $this->t('“{word}” is repeated.', ['word' => $current->text]),
                offset: $previous->offset,
                length: $length,
                suggestions: [$current->text],
                replacement: $current->text,
            );
        }

        return $issues;
    }
}
