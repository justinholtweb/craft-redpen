<?php

namespace justinholtweb\redpen\rules\style;

use justinholtweb\redpen\models\Issue;
use justinholtweb\redpen\rules\BaseRule;
use justinholtweb\redpen\text\Fragment;
use justinholtweb\redpen\text\Sentences;

/**
 * Flags likely passive constructions — a form of "to be" followed by a past participle.
 *
 * Detecting passive voice properly needs a parser. This is the standard heuristic, and it is honest
 * about being one: it ships as a notice, and it only fires on the shapes that are almost always
 * passive, because a rule that cries wolf on "is available" gets switched off within a day.
 */
class PassiveVoiceRule extends BaseRule
{
    /**
     * Forms of "to be" that can head a passive construction.
     */
    private const BE_FORMS = [
        'am', 'is', 'are', 'was', 'were', 'be', 'been', 'being',
        // Modal + be reads the same way: "can be found".
        "isn't", "aren't", "wasn't", "weren't",
    ];

    /**
     * Irregular past participles, which the -ed test cannot find.
     */
    private const IRREGULAR_PARTICIPLES = [
        'been', 'born', 'brought', 'built', 'bought', 'caught', 'chosen', 'come', 'cut', 'done',
        'drawn', 'driven', 'eaten', 'fallen', 'felt', 'found', 'given', 'gone', 'grown', 'held',
        'hidden', 'hit', 'kept', 'known', 'laid', 'led', 'left', 'lost', 'made', 'meant', 'met',
        'paid', 'put', 'read', 'run', 'said', 'seen', 'sent', 'set', 'shown', 'shut', 'sold',
        'spent', 'split', 'spoken', 'stolen', 'taken', 'taught', 'told', 'thought', 'thrown',
        'understood', 'won', 'written', 'kept', 'begun', 'broken', 'dealt', 'heard',
    ];

    /**
     * Words ending in -ed that are ordinary adjectives, not participles in a passive construction.
     */
    private const ADJECTIVAL_ED = [
        'red', 'bed', 'fed', 'wed', 'led', 'tired', 'interested', 'excited', 'pleased', 'limited',
        'detailed', 'advanced', 'dedicated', 'complicated', 'related', 'aged', 'sacred', 'wicked',
        'naked', 'rugged', 'talented', 'gifted', 'skilled', 'qualified', 'experienced',
    ];

    public function id(): string
    {
        return 'style.passive-voice';
    }

    public function label(): string
    {
        return 'Passive voice';
    }

    public function description(): string
    {
        return 'Flags likely passive constructions, which usually read better rewritten so the actor '
            . 'comes first. Heuristic — expect the occasional false positive.';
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
        // A matter of taste, and noisy on technical copy where passive is often the right choice.
        return false;
    }

    public function check(Fragment $fragment, array $options = []): array
    {
        $issues = [];

        foreach (Sentences::split($fragment->text()) as $sentence) {
            if ($sentence->isFragmentary()) {
                continue;
            }

            $words = $sentence->words();

            foreach ($words as $index => $word) {
                if (!in_array($word->lower(), self::BE_FORMS, true)) {
                    continue;
                }

                // Allow one adverb between the auxiliary and the participle: "was quickly resolved".
                $participle = $this->participleAfter($words, $index);

                if ($participle === null) {
                    continue;
                }

                $length = $participle->offset + $participle->length() - $word->offset;

                $issues[] = $this->issue(
                    message: $this->t('“{phrase}” looks passive — consider naming who does it.', [
                        'phrase' => substr($fragment->text(), $word->offset, $length),
                    ]),
                    offset: $word->offset,
                    length: $length,
                );
            }
        }

        return $issues;
    }

    /**
     * The past participle following a "to be" form, if one is there.
     *
     * @param \justinholtweb\redpen\text\Word[] $words
     */
    private function participleAfter(array $words, int $index): ?\justinholtweb\redpen\text\Word
    {
        foreach ([1, 2] as $step) {
            $candidate = $words[$index + $step] ?? null;

            if ($candidate === null) {
                return null;
            }

            if ($this->isParticiple($candidate->lower())) {
                return $candidate;
            }

            // Only an adverb may sit between the two halves; anything else breaks the construction.
            if ($step === 1 && !str_ends_with($candidate->lower(), 'ly')) {
                return null;
            }
        }

        return null;
    }

    private function isParticiple(string $word): bool
    {
        if (in_array($word, self::ADJECTIVAL_ED, true)) {
            return false;
        }

        if (in_array($word, self::IRREGULAR_PARTICIPLES, true)) {
            return true;
        }

        // "-ed" on something long enough to be a verb. Short words are mostly adjectives and nouns.
        return strlen($word) > 4 && str_ends_with($word, 'ed');
    }
}
