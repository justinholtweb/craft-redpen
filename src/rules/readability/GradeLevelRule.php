<?php

namespace justinholtweb\redpen\rules\readability;

use justinholtweb\redpen\models\Issue;
use justinholtweb\redpen\rules\BaseRule;
use justinholtweb\redpen\text\Fragment;
use justinholtweb\redpen\text\Sentences;

/**
 * Scores the whole fragment with Flesch-Kincaid and flags it when it reads above a target grade.
 *
 * Unlike every other rule this one is about the text as a whole, so it reports a single issue anchored
 * at the start rather than highlighting a span.
 *
 * Readability formulas are blunt instruments — they count syllables, not sense — so this is a notice,
 * and it refuses to score short passages at all, where the numbers are meaningless.
 */
class GradeLevelRule extends BaseRule
{
    /**
     * Below this many words the score swings wildly on a single sentence.
     */
    private const MINIMUM_WORDS = 60;

    public function id(): string
    {
        return 'readability.grade-level';
    }

    public function label(): string
    {
        return 'Reading grade level';
    }

    public function description(): string
    {
        return 'Scores the text with Flesch-Kincaid and flags it when it reads harder than your target. '
            . 'Ignores passages under 60 words, where the score means nothing.';
    }

    public function category(): string
    {
        return Issue::CATEGORY_READABILITY;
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
            'maxGrade' => [
                'type' => 'number',
                'label' => 'Target grade level',
                'instructions' => 'US school grade. Plain-language guidance for a general audience is '
                    . '8–10; specialist and technical writing runs higher.',
                'default' => 12,
                'min' => 1,
                'max' => 20,
            ],
        ];
    }

    public function check(Fragment $fragment, array $options = []): array
    {
        $options = $this->resolveOptions($options);
        $maxGrade = (int)($options['maxGrade'] ?? 12);

        $sentences = array_values(array_filter(
            Sentences::split($fragment->text()),
            fn($sentence) => !$sentence->isFragmentary(),
        ));

        if ($sentences === []) {
            return [];
        }

        $wordCount = 0;
        $syllableCount = 0;

        foreach ($sentences as $sentence) {
            foreach ($sentence->words() as $word) {
                $wordCount++;
                $syllableCount += $word->syllables();
            }
        }

        if ($wordCount < self::MINIMUM_WORDS) {
            return [];
        }

        $sentenceCount = count($sentences);

        // Flesch-Kincaid grade level.
        $grade = (0.39 * ($wordCount / $sentenceCount))
            + (11.8 * ($syllableCount / $wordCount))
            - 15.59;

        $grade = round($grade, 1);

        if ($grade <= $maxGrade) {
            return [];
        }

        return [
            $this->issue(
                message: $this->t('This reads at grade {grade}, above your target of {max}. Shorter sentences and plainer words will bring it down.', [
                    'grade' => $grade,
                    'max' => $maxGrade,
                ]),
                offset: 0,
                length: 0,
            ),
        ];
    }
}
