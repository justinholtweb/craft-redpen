<?php

namespace justinholtweb\redpen\text;

/**
 * Turns rich-text field values into checkable plain text while remembering where every character
 * came from.
 *
 * This is deliberately a tokeniser rather than a DOM walk. `DOMDocument` throws away byte offsets,
 * and without offsets the review panel cannot highlight anything — so we scan the source once,
 * emitting text runs and recording each one's position.
 *
 * Two other things it has to get right:
 *
 * - **Block boundaries become sentence boundaries.** Without injecting a break at `</p>`, a heading
 *   and the paragraph under it read as one run-on sentence and every sentence-scoped rule misfires.
 * - **`<script>` and `<style>` bodies are not prose.** Their contents are skipped entirely.
 */
class HtmlText
{
    /**
     * Tags whose boundaries end a sentence.
     */
    private const BLOCK_TAGS = [
        'address', 'article', 'aside', 'blockquote', 'dd', 'div', 'dl', 'dt', 'fieldset',
        'figcaption', 'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header',
        'hr', 'li', 'main', 'nav', 'ol', 'p', 'pre', 'section', 'table', 'tbody', 'td', 'tfoot',
        'th', 'thead', 'tr', 'ul',
    ];

    /**
     * Tags whose contents are code or markup, never prose.
     */
    private const OPAQUE_TAGS = ['script', 'style', 'template', 'svg'];

    /**
     * Converts an HTML string to plain text plus a map back to the source.
     */
    public static function toPlain(string $html): PlainText
    {
        $map = new OffsetMap();
        $plain = '';
        $length = strlen($html);
        $i = 0;

        // Set while inside <script>/<style>/etc so their bodies are dropped.
        $skipUntilClose = null;

        while ($i < $length) {
            $next = strpos($html, '<', $i);

            if ($next === false) {
                if ($skipUntilClose === null) {
                    self::emitText($plain, $map, substr($html, $i), $i);
                }
                break;
            }

            if ($next > $i && $skipUntilClose === null) {
                self::emitText($plain, $map, substr($html, $i, $next - $i), $i);
            }

            $tagEnd = self::findTagEnd($html, $next);

            if ($tagEnd === null) {
                // An unclosed `<` at the end of the value — treat the rest as text.
                if ($skipUntilClose === null) {
                    self::emitText($plain, $map, substr($html, $next), $next);
                }
                break;
            }

            $tag = substr($html, $next, $tagEnd - $next + 1);
            $name = self::tagName($tag);
            $isClosing = str_starts_with($tag, '</');

            if ($skipUntilClose !== null) {
                if ($isClosing && $name === $skipUntilClose) {
                    $skipUntilClose = null;
                }
                $i = $tagEnd + 1;
                continue;
            }

            if (!$isClosing && in_array($name, self::OPAQUE_TAGS, true) && !str_ends_with($tag, '/>')) {
                $skipUntilClose = $name;
                $i = $tagEnd + 1;
                continue;
            }

            if ($name === 'br') {
                self::emitBreak($plain, $map, "\n", $next);
            } elseif (in_array($name, self::BLOCK_TAGS, true)) {
                self::emitBreak($plain, $map, "\n\n", $next);
            }

            $i = $tagEnd + 1;
        }

        return self::collapse($plain, $map);
    }

    /**
     * Emits a run of literal text, decoding entities and mapping each piece back to the source.
     */
    private static function emitText(string &$plain, OffsetMap $map, string $text, int $sourceOffset): void
    {
        if ($text === '') {
            return;
        }

        $offset = 0;

        // Entities are the only place where plain and source lengths diverge inside a text run, so
        // split on them and map the literal stretches between one-to-one.
        if (preg_match_all('/&(?:#\d+|#[xX][0-9a-fA-F]+|[a-zA-Z][a-zA-Z0-9]{1,31});/', $text, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as [$entity, $entityOffset]) {
                if ($entityOffset > $offset) {
                    $literal = substr($text, $offset, $entityOffset - $offset);
                    $map->append(strlen($literal), $sourceOffset + $offset, strlen($literal));
                    $plain .= $literal;
                }

                $decoded = html_entity_decode($entity, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $map->append(strlen($decoded), $sourceOffset + $entityOffset, strlen($entity));
                $plain .= $decoded;

                $offset = $entityOffset + strlen($entity);
            }
        }

        if ($offset < strlen($text)) {
            $literal = substr($text, $offset);
            $map->append(strlen($literal), $sourceOffset + $offset, strlen($literal));
            $plain .= $literal;
        }
    }

    /**
     * Emits synthetic whitespace for a block boundary — plain text with no source width.
     *
     * Repeated boundaries (`</p><p>`) would otherwise stack up newlines, so a break is skipped when
     * the text already ends in one.
     */
    private static function emitBreak(string &$plain, OffsetMap $map, string $break, int $sourceOffset): void
    {
        if ($plain === '' || str_ends_with($plain, "\n\n")) {
            return;
        }

        if ($break === "\n\n" && str_ends_with($plain, "\n")) {
            $break = "\n";
        }

        $map->append(strlen($break), $sourceOffset, 0);
        $plain .= $break;
    }

    /**
     * Normalises runs of intra-line whitespace to single spaces.
     *
     * HTML source is full of newlines and indentation that carry no meaning once rendered, and they
     * would otherwise show up inside every excerpt and break sentence splitting. Paragraph breaks
     * survive; everything else collapses.
     *
     * The map is rebuilt rather than adjusted, since collapsing changes plain offsets.
     */
    private static function collapse(string $plain, OffsetMap $map): PlainText
    {
        $collapsed = '';
        $rebuilt = new OffsetMap();
        $length = strlen($plain);
        $i = 0;

        while ($i < $length) {
            $char = $plain[$i];

            if ($char !== ' ' && $char !== "\t" && $char !== "\n" && $char !== "\r") {
                $rebuilt->append(1, $map->toSource($i), 1);
                $collapsed .= $char;
                $i++;
                continue;
            }

            // Measure the whole whitespace run, then decide what it collapses to.
            $runStart = $i;
            $newlines = 0;

            while ($i < $length && in_array($plain[$i], [' ', "\t", "\n", "\r"], true)) {
                if ($plain[$i] === "\n") {
                    $newlines++;
                }
                $i++;
            }

            if ($collapsed === '') {
                // Leading whitespace is dropped entirely.
                continue;
            }

            $replacement = $newlines >= 2 ? "\n\n" : ($newlines === 1 ? "\n" : ' ');

            // Keep the run's real source width so a highlight spanning a space still covers it.
            // A run made purely of injected block breaks has no source width, and stays synthetic.
            $sourceStart = $map->toSource($runStart);
            $sourceWidth = max(0, $map->toSource($i - 1) + 1 - $sourceStart);

            $rebuilt->append(strlen($replacement), $sourceStart, $sourceWidth);
            $collapsed .= $replacement;
        }

        $collapsed = rtrim($collapsed);

        return new PlainText($collapsed, $rebuilt);
    }

    /**
     * The spans of a source value that are markup rather than prose — tags and entities.
     *
     * Rules that work in source space need this. Whitespace and punctuation inside `<a href="…">` or
     * `&nbsp;` is not editorial copy, and flagging it would bury the real findings.
     *
     * @return array<int, array{0: int, 1: int}> `[start, end)` pairs, in ascending order
     */
    public static function markupRanges(string $html): array
    {
        $ranges = [];
        $length = strlen($html);
        $i = 0;

        while ($i < $length) {
            $next = strpos($html, '<', $i);

            if ($next === false) {
                break;
            }

            $tagEnd = self::findTagEnd($html, $next);

            if ($tagEnd === null) {
                break;
            }

            $ranges[] = [$next, $tagEnd + 1];
            $i = $tagEnd + 1;
        }

        if (preg_match_all('/&(?:#\d+|#[xX][0-9a-fA-F]+|[a-zA-Z][a-zA-Z0-9]{1,31});/', $html, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as [$entity, $offset]) {
                $ranges[] = [$offset, $offset + strlen($entity)];
            }
        }

        usort($ranges, fn(array $a, array $b) => $a[0] <=> $b[0]);

        return $ranges;
    }

    /**
     * Whether a span overlaps any markup range.
     *
     * @param array<int, array{0: int, 1: int}> $ranges
     */
    public static function overlapsMarkup(array $ranges, int $offset, int $length): bool
    {
        $end = $offset + max(1, $length);

        foreach ($ranges as [$start, $stop]) {
            if ($start >= $end) {
                // Ranges are sorted, so nothing further can overlap.
                return false;
            }

            if ($stop > $offset) {
                return true;
            }
        }

        return false;
    }

    /**
     * Finds the `>` that closes the tag starting at `$start`, ignoring any inside quoted attributes.
     */
    private static function findTagEnd(string $html, int $start): ?int
    {
        $length = strlen($html);
        $quote = null;

        for ($i = $start + 1; $i < $length; $i++) {
            $char = $html[$i];

            if ($quote !== null) {
                if ($char === $quote) {
                    $quote = null;
                }
                continue;
            }

            if ($char === '"' || $char === "'") {
                $quote = $char;
                continue;
            }

            if ($char === '>') {
                return $i;
            }
        }

        return null;
    }

    /**
     * Lowercased tag name from a full tag string, or '' if it isn't a recognisable element.
     */
    private static function tagName(string $tag): string
    {
        if (!preg_match('/^<\/?\s*([a-zA-Z][a-zA-Z0-9:-]*)/', $tag, $match)) {
            return '';
        }

        return strtolower($match[1]);
    }
}
