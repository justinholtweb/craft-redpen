<?php

namespace justinholtweb\redpen\rules;

use justinholtweb\redpen\models\Issue;
use justinholtweb\redpen\text\Fragment;

/**
 * Base for rules that flag words or phrases from a list.
 *
 * Most of the rule library is this shape — banned terms, weasel words, inclusive-language swaps —
 * so the matching, word-boundary handling and case logic live here once.
 *
 * Phrases are matched on word boundaries, which matters more than it sounds: without them "utilise"
 * matches inside "utilisation" and every plural noun trips its own singular rule.
 */
abstract class PhraseRule extends BaseRule
{
    /**
     * The phrases this rule looks for, as `phrase => suggestion|null`.
     *
     * A null suggestion means "we object but have no single replacement". Multiple alternatives go in
     * one string separated by `|` and are split into suggestions.
     *
     * @return array<string, string|null>
     */
    abstract protected function phrases(): array;

    /**
     * The message shown for a match. `{phrase}` and `{suggestion}` are substituted.
     */
    protected function messageTemplate(): string
    {
        return '“{phrase}” — consider “{suggestion}”.';
    }

    /**
     * Message used when a phrase has no suggested replacement.
     */
    protected function bareMessageTemplate(): string
    {
        return '“{phrase}” is discouraged here.';
    }

    /**
     * Whether matching is case-sensitive. Off for word lists, on for capitalisation rules.
     *
     * Takes the resolved options so a rule can expose this as a profile setting. Rules are held as
     * singletons in the registry, so this must stay a parameter — stashing it on the instance would
     * leak one element's configuration into the next one checked.
     *
     * @param array<string, mixed> $options
     */
    protected function caseSensitive(array $options = []): bool
    {
        return false;
    }

    /**
     * Extra phrases contributed by profile options, merged over the built-in list.
     *
     * @param array<string, mixed> $options
     * @return array<string, string|null>
     */
    protected function extraPhrases(array $options): array
    {
        return [];
    }

    public function check(Fragment $fragment, array $options = []): array
    {
        $options = $this->resolveOptions($options);
        $phrases = array_merge($this->phrases(), $this->extraPhrases($options));

        if ($phrases === []) {
            return [];
        }

        $text = $fragment->text();
        $caseSensitive = $this->caseSensitive($options);
        $issues = [];

        foreach ($phrases as $phrase => $suggestion) {
            $phrase = (string)$phrase;

            if (trim($phrase) === '') {
                continue;
            }

            foreach ($this->matches($text, $phrase, $caseSensitive) as [$offset, $length]) {
                $issues[] = $this->issue(
                    message: $this->buildMessage($phrase, $suggestion),
                    offset: $offset,
                    length: $length,
                    suggestions: $this->splitSuggestions($suggestion),
                    replacement: $this->replacementFor($suggestion),
                );
            }
        }

        // Matching walks the phrase list, so findings come out in phrase order. Sort by position, since
        // a rule's output should read in the order the reader meets it.
        usort($issues, fn(Issue $a, Issue $b) => $a->offset <=> $b->offset);

        return $issues;
    }

    /**
     * Every word-boundary match of a phrase in the text.
     *
     * @return array<int, array{0: int, 1: int}> `[offset, length]` pairs
     */
    protected function matches(string $text, string $phrase, bool $caseSensitive = false): array
    {
        // Internal whitespace in a phrase matches any run of whitespace, so "in order to" still
        // matches across a line break in the source.
        $pattern = preg_replace('/\s+/', '\s+', preg_quote($phrase, '/'));

        // `\b` only anchors next to word characters. A phrase that starts or ends with punctuation
        // (" - ", "etc.") would never match with it, so each side is anchored only when it can be.
        $left = preg_match('/^[\p{L}\p{N}]/u', $phrase) ? '\b' : '';
        $right = preg_match('/[\p{L}\p{N}]$/u', $phrase) ? '\b' : '';

        $flags = 'u' . ($caseSensitive ? '' : 'i');
        $found = [];

        if (preg_match_all("/{$left}{$pattern}{$right}/{$flags}", $text, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as [$match, $offset]) {
                $found[] = [$offset, strlen($match)];
            }
        }

        return $found;
    }

    /**
     * @return string[]
     */
    protected function splitSuggestions(?string $suggestion): array
    {
        if ($suggestion === null || trim($suggestion) === '') {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode('|', $suggestion))));
    }

    /**
     * A replacement is only offered when there is exactly one unambiguous alternative.
     *
     * Offering the first of several would put a one-click "fix" behind a coin flip.
     */
    protected function replacementFor(?string $suggestion): ?string
    {
        $suggestions = $this->splitSuggestions($suggestion);

        return count($suggestions) === 1 ? $suggestions[0] : null;
    }

    protected function buildMessage(string $phrase, ?string $suggestion): string
    {
        $suggestions = $this->splitSuggestions($suggestion);

        if ($suggestions === []) {
            return $this->t($this->bareMessageTemplate(), ['phrase' => $phrase]);
        }

        return $this->t($this->messageTemplate(), [
            'phrase' => $phrase,
            'suggestion' => implode('” or “', $suggestions),
        ]);
    }

    /**
     * Parses a newline- or comma-separated option into a phrase map.
     *
     * Accepts `banned => preferred` on each line, or a bare phrase for "no suggestion". This is the
     * format the profile editor writes, and it is forgiving on purpose — editors fill these in.
     *
     * @return array<string, string|null>
     */
    protected static function parseTermList(mixed $value): array
    {
        if (is_array($value)) {
            return array_filter($value, fn($v, $k) => trim((string)$k) !== '', ARRAY_FILTER_USE_BOTH);
        }

        if (!is_string($value) || trim($value) === '') {
            return [];
        }

        $terms = [];

        foreach (preg_split('/[\r\n]+/', $value) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            // `=>`, `=` and `:` all read naturally as "becomes"; accept whichever they typed.
            if (preg_match('/^(.+?)\s*(?:=>|=|:)\s*(.*)$/', $line, $match)) {
                $from = trim($match[1]);
                $to = trim($match[2]);
                $terms[$from] = $to !== '' ? $to : null;
                continue;
            }

            $terms[$line] = null;
        }

        return $terms;
    }

    public function defaultSeverity(): string
    {
        return Issue::SEVERITY_WARNING;
    }
}
