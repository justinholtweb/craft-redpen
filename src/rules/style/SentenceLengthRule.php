<?php

namespace justinholtweb\redpen\rules\style;

use justinholtweb\redpen\models\Issue;
use justinholtweb\redpen\rules\BaseRule;
use justinholtweb\redpen\text\Fragment;
use justinholtweb\redpen\text\Sentences;

/**
 * Flags sentences past a configurable word count.
 *
 * Off by default — the right ceiling depends entirely on the publication, and guessing wrong makes
 * RedPen look broken on the first entry someone checks.
 */
class SentenceLengthRule extends BaseRule
{
    public function id(): string
    {
        return 'style.sentence-length';
    }

    public function label(): string
    {
        return 'Sentence length';
    }

    public function description(): string
    {
        return 'Flags sentences longer than your chosen word count. Long sentences are not wrong, but '
            . 'they are where readers get lost.';
    }

    public function category(): string
    {
        return Issue::CATEGORY_STYLE;
    }

    public function defaultSeverity(): string
    {
        return Issue::SEVERITY_NOTICE;
    }

    public function enabledByDefault(): bool
    {
        return false;
    }

    public function options(): array
    {
        return [
            'maxWords' => [
                'type' => 'number',
                'label' => 'Maximum words per sentence',
                'instructions' => 'Plain-English guidance is 25–30. Technical writing runs longer.',
                'default' => 30,
                'min' => 5,
                'max' => 200,
            ],
        ];
    }

    public function check(Fragment $fragment, array $options = []): array
    {
        $options = $this->resolveOptions($options);
        $max = max(5, (int)($options['maxWords'] ?? 30));
        $issues = [];

        foreach (Sentences::split($fragment->text()) as $sentence) {
            // A heading is not a sentence, and lists of proper nouns legitimately run long.
            if ($sentence->isFragmentary()) {
                continue;
            }

            $count = $sentence->wordCount();

            if ($count <= $max) {
                continue;
            }

            $issues[] = $this->issue(
                message: $this->t('This sentence is {count} words long — your limit is {max}.', [
                    'count' => $count,
                    'max' => $max,
                ]),
                offset: $sentence->offset,
                length: $sentence->length(),
            );
        }

        return $issues;
    }
}
