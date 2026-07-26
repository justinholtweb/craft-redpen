<?php

namespace justinholtweb\redpen\text;

/**
 * Splits prose into sentences, keeping each sentence's offset in the text it came from.
 *
 * A regex on `[.!?]` is not good enough for editorial copy — it breaks on "Dr. Smith", "e.g.",
 * "Craft 5.3" and "$1.5M", and every false split makes sentence-length and passive-voice rules
 * report nonsense. So terminators are checked against a short abbreviation list and against the
 * shape of what follows.
 */
class Sentences
{
    /**
     * Abbreviations whose trailing period does not end a sentence.
     */
    private const ABBREVIATIONS = [
        'mr', 'mrs', 'ms', 'dr', 'prof', 'sr', 'jr', 'st', 'mt', 'rev', 'hon', 'gen', 'col', 'sgt',
        'capt', 'lt', 'gov', 'sen', 'rep', 'pres', 'supt', 'det',
        'inc', 'ltd', 'llc', 'llp', 'co', 'corp', 'dept', 'univ', 'assn', 'bros',
        'jan', 'feb', 'mar', 'apr', 'jun', 'jul', 'aug', 'sep', 'sept', 'oct', 'nov', 'dec',
        'mon', 'tue', 'tues', 'wed', 'thu', 'thur', 'thurs', 'fri', 'sat', 'sun',
        'eg', 'ie', 'etc', 'vs', 'viz', 'cf', 'al', 'approx', 'est', 'min', 'max', 'no', 'vol',
        'fig', 'ed', 'pp', 'ca', 'circa', 'am', 'pm',
        'us', 'usa', 'uk', 'eu', 'un', 'dc',
    ];

    /**
     * @return Sentence[]
     */
    public static function split(string $text): array
    {
        $sentences = [];
        $length = strlen($text);
        $start = 0;
        $i = 0;

        while ($i < $length) {
            $char = $text[$i];

            if ($char !== '.' && $char !== '!' && $char !== '?' && $char !== "\n") {
                $i++;
                continue;
            }

            // A paragraph break always ends a sentence, terminator or not.
            if ($char === "\n") {
                $sentences[] = self::make($text, $start, $i - $start);
                $i = self::skipSpace($text, $i);
                $start = $i;
                continue;
            }

            // Run of terminators — "Really?!" ends once, after the last of them.
            $end = $i;
            while ($end + 1 < $length && in_array($text[$end + 1], ['.', '!', '?'], true)) {
                $end++;
            }

            // Closing quotes and brackets belong to the sentence they close.
            while ($end + 1 < $length && in_array($text[$end + 1], ['"', "'", ')', ']', '”', '’'], true)) {
                $end++;
            }

            if (!self::isTerminator($text, $i, $end, $length)) {
                $i = $end + 1;
                continue;
            }

            $sentences[] = self::make($text, $start, $end - $start + 1);
            $i = self::skipSpace($text, $end + 1);
            $start = $i;
        }

        if ($start < $length) {
            $sentences[] = self::make($text, $start, $length - $start);
        }

        return array_values(array_filter($sentences, fn(Sentence $s) => trim($s->text) !== ''));
    }

    /**
     * Whether the terminator at `$i` genuinely ends a sentence.
     */
    private static function isTerminator(string $text, int $i, int $end, int $length): bool
    {
        // `!` and `?` are unambiguous; only the period needs defending.
        if ($text[$i] !== '.' || $end > $i) {
            return true;
        }

        // End of the text — nothing follows to disqualify it.
        if ($end + 1 >= $length) {
            return true;
        }

        $next = $text[$end + 1];

        // "1.5", "v2.3" — a digit either side means it is a decimal point.
        if (ctype_digit($next) && $i > 0 && ctype_digit($text[$i - 1])) {
            return false;
        }

        // A terminator must be followed by whitespace. "example.com" is not two sentences.
        if ($next !== ' ' && $next !== "\n" && $next !== "\t" && $next !== "\r") {
            return false;
        }

        // Single initial — "J. Holt".
        $word = self::wordBefore($text, $i);
        if (strlen($word) === 1 && ctype_upper($word)) {
            return false;
        }

        if (in_array(strtolower($word), self::ABBREVIATIONS, true)) {
            return false;
        }

        // A real sentence break is followed by something that can start a sentence. Lowercase after
        // whitespace usually means the period was an abbreviation we do not know about.
        $following = self::firstWordAfter($text, $end + 1);
        if ($following !== '' && ctype_lower($following[0])) {
            return false;
        }

        return true;
    }

    /**
     * The alphanumeric word immediately before an offset.
     */
    private static function wordBefore(string $text, int $offset): string
    {
        $word = '';

        for ($i = $offset - 1; $i >= 0; $i--) {
            if (!ctype_alnum($text[$i])) {
                break;
            }
            $word = $text[$i] . $word;
        }

        return $word;
    }

    /**
     * The first word at or after an offset, skipping whitespace.
     */
    private static function firstWordAfter(string $text, int $offset): string
    {
        $length = strlen($text);
        $i = self::skipSpace($text, $offset);
        $word = '';

        while ($i < $length && !ctype_space($text[$i])) {
            $word .= $text[$i];
            $i++;
        }

        return $word;
    }

    private static function skipSpace(string $text, int $offset): int
    {
        $length = strlen($text);

        while ($offset < $length && ctype_space($text[$offset])) {
            $offset++;
        }

        return $offset;
    }

    /**
     * Builds a sentence, trimming surrounding whitespace but keeping the offset honest.
     */
    private static function make(string $text, int $start, int $length): Sentence
    {
        $raw = substr($text, $start, $length);
        $trimmed = ltrim($raw);
        $start += strlen($raw) - strlen($trimmed);
        $trimmed = rtrim($trimmed);

        return new Sentence($trimmed, $start);
    }
}
