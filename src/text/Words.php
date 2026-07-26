<?php

namespace justinholtweb\redpen\text;

/**
 * Word tokenising and syllable counting.
 *
 * Offsets are preserved through tokenising so a rule that objects to one word can point at exactly
 * that word in the editor.
 */
class Words
{
    /**
     * Splits text into words, keeping internal apostrophes and hyphens.
     *
     * `$baseOffset` is added to every word's offset, so words tokenised out of a sentence still carry
     * positions relative to the whole fragment.
     *
     * @return Word[]
     */
    public static function split(string $text, int $baseOffset = 0): array
    {
        $words = [];

        // Letters, then any number of letter/digit/apostrophe/hyphen runs. Curly apostrophes count,
        // otherwise "don’t" tokenises as two words and every contraction looks misspelled.
        $pattern = '/[\p{L}][\p{L}\p{N}]*(?:[\'’\-][\p{L}\p{N}]+)*/u';

        if (preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as [$word, $offset]) {
                $words[] = new Word($word, $baseOffset + $offset);
            }
        }

        return $words;
    }

    /**
     * Estimates the syllable count of an English word.
     *
     * Readability formulas need syllables, and doing it properly needs a pronunciation dictionary.
     * This is the standard vowel-group heuristic with the usual corrections — good enough for a
     * grade-level estimate, and deliberately not presented as more precise than that.
     */
    public static function syllables(string $word): int
    {
        $word = strtolower(preg_replace('/[^a-z]/i', '', $word) ?? '');

        if ($word === '') {
            return 0;
        }

        if (strlen($word) <= 3) {
            return 1;
        }

        // A trailing silent 'e' is not a syllable — but 'le' after a consonant is ("table").
        $word = preg_replace('/(?:[^laeiouy]es|ed|[^laeiouy]e)$/', '', $word) ?? $word;
        $word = preg_replace('/^y/', '', $word) ?? $word;

        preg_match_all('/[aeiouy]{1,2}/', $word, $matches);

        return max(1, count($matches[0]));
    }

    /**
     * Whether a word counts as "complex" for readability purposes — three or more syllables.
     */
    public static function isComplex(string $word): bool
    {
        return self::syllables($word) >= 3;
    }
}
