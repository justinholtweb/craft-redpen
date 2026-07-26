<?php

namespace justinholtweb\redpen\text;

/**
 * A plain-text rendering of some source value, paired with the map back to that source.
 */
class PlainText
{
    public function __construct(
        public readonly string $text,
        public readonly OffsetMap $map,
    ) {
    }

    public function isEmpty(): bool
    {
        return trim($this->text) === '';
    }

    /**
     * @return array{0: int, 1: int} `[sourceStart, sourceLength]`
     */
    public function toSourceRange(int $offset, int $length): array
    {
        return $this->map->toSourceRange($offset, $length);
    }

    /**
     * A short window of text around a span, for showing the reader what was flagged.
     *
     * Windows are trimmed back to word boundaries where possible, and ellipsed when clipped, so an
     * excerpt never starts or ends mid-word.
     */
    public function excerpt(int $offset, int $length, int $padding = 40): string
    {
        $start = max(0, $offset - $padding);
        $end = min(strlen($this->text), $offset + $length + $padding);

        $before = substr($this->text, $start, $offset - $start);
        $match = substr($this->text, $offset, $length);
        $after = substr($this->text, $offset + $length, $end - ($offset + $length));

        if ($start > 0 && ($space = strpos($before, ' ')) !== false) {
            $before = substr($before, $space + 1);
        }

        if ($end < strlen($this->text) && ($space = strrpos($after, ' ')) !== false) {
            $after = substr($after, 0, $space);
        }

        $excerpt = trim(preg_replace('/\s+/', ' ', $before . $match . $after) ?? '');

        return ($start > 0 ? '…' : '') . $excerpt . ($end < strlen($this->text) ? '…' : '');
    }

    /**
     * Wraps a plain string with an identity map, for values that were never markup.
     */
    public static function fromPlain(string $text): self
    {
        return new self($text, OffsetMap::identity(strlen($text)));
    }
}
