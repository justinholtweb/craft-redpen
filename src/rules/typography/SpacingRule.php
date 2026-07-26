<?php

namespace justinholtweb\redpen\rules\typography;

use justinholtweb\redpen\models\Issue;
use justinholtweb\redpen\rules\BaseRule;
use justinholtweb\redpen\text\Fragment;
use justinholtweb\redpen\text\HtmlText;

/**
 * Flags spacing mistakes that survive copy-paste: double spaces, space before punctuation, and
 * missing space after it.
 *
 * These run against the *source* value rather than the plain-text rendering, because the plain-text
 * pass deliberately collapses whitespace — checking there would find nothing.
 */
class SpacingRule extends BaseRule
{
    public function id(): string
    {
        return 'typography.spacing';
    }

    public function label(): string
    {
        return 'Spacing and punctuation';
    }

    public function description(): string
    {
        return 'Finds double spaces, spaces before punctuation, and missing spaces after it — the '
            . 'usual residue of pasting from Word.';
    }

    public function category(): string
    {
        return Issue::CATEGORY_TYPOGRAPHY;
    }

    public function defaultSeverity(): string
    {
        return Issue::SEVERITY_NOTICE;
    }

    public function prosePartOnly(): bool
    {
        return false;
    }

    /**
     * The plain-text pass collapses whitespace, so this has to read the raw value.
     */
    public function worksInSourceSpace(): bool
    {
        return true;
    }

    public function check(Fragment $fragment, array $options = []): array
    {
        $text = $this->subject($fragment);
        $markup = $this->markupRanges($fragment);
        $issues = [];

        // Two or more spaces mid-line. Newlines are excluded so paragraph breaks are left alone.
        if (preg_match_all('/[^\S\n]{2,}/', $text, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as [$match, $offset]) {
                // Indented markup is formatting, not a spacing error.
                if (HtmlText::overlapsMarkup($markup, $offset, strlen($match))) {
                    continue;
                }

                $issues[] = $this->issue(
                    message: $this->t('{count} consecutive spaces — use one.', ['count' => strlen($match)]),
                    offset: $offset,
                    length: strlen($match),
                    suggestions: [' '],
                    replacement: ' ',
                );
            }
        }

        // Space before punctuation. Excludes the cases where it is legitimate: an em dash used as an
        // aside, and an ellipsis.
        if (preg_match_all('/[^\S\n]+([,.;:!?])/', $text, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as $i => [$match, $offset]) {
                $punctuation = $matches[1][$i][0];

                if (HtmlText::overlapsMarkup($markup, $offset, strlen($match))) {
                    continue;
                }

                // "Yes ..." and decimals inside numbers are not errors.
                if ($punctuation === '.' && substr($text, $offset + strlen($match), 2) === '..') {
                    continue;
                }

                $issues[] = $this->issue(
                    message: $this->t('Remove the space before “{mark}”.', ['mark' => $punctuation]),
                    offset: $offset,
                    length: strlen($match),
                    suggestions: [$punctuation],
                    replacement: $punctuation,
                );
            }
        }

        // Missing space after punctuation. Skips decimals, times, URLs and abbreviations by requiring
        // a letter on the right and not being inside a token that looks like a URL or number.
        if (preg_match_all('/([,;:])(?=[\p{L}])/u', $text, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[1] as [$match, $offset]) {
                if (HtmlText::overlapsMarkup($markup, $offset, 1)) {
                    continue;
                }

                if ($this->looksLikeUrlOrCode($text, $offset)) {
                    continue;
                }

                $issues[] = $this->issue(
                    message: $this->t('Add a space after “{mark}”.', ['mark' => $match]),
                    offset: $offset,
                    length: 1,
                    suggestions: [$match . ' '],
                    replacement: $match . ' ',
                );
            }
        }

        return $issues;
    }

    /**
     * Whether the offset sits inside something that legitimately has no space after punctuation.
     *
     * URLs, times and code all trip the missing-space test, and flagging "https://example.com" as a
     * punctuation error is exactly the kind of noise that gets a rule disabled.
     */
    private function looksLikeUrlOrCode(string $text, int $offset): bool
    {
        $tokenStart = $offset;
        while ($tokenStart > 0 && !ctype_space($text[$tokenStart - 1])) {
            $tokenStart--;
        }

        $tokenEnd = $offset;
        $length = strlen($text);
        while ($tokenEnd < $length && !ctype_space($text[$tokenEnd])) {
            $tokenEnd++;
        }

        $token = substr($text, $tokenStart, $tokenEnd - $tokenStart);

        return (bool)preg_match('#(?:https?://|www\.|@|/|\\\\|\d:\d)#', $token);
    }
}
