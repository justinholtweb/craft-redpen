<?php

namespace justinholtweb\redpen\text;

/**
 * Maps offsets in a plain-text rendering back to offsets in the source value it came from.
 *
 * Rules operate on plain text — they should not have to know about markup or entities. But the
 * review panel has to highlight the offending phrase in the *original* field value, which means
 * every plain-text offset needs a route home.
 *
 * The map is a list of segments rather than a per-character lookup, because almost all of the
 * mapping is linear: a run of literal text advances plain and source offsets in lockstep. Only
 * entities and stripped markup break that, and those get their own segments.
 */
class OffsetMap
{
    /**
     * @var array<int, array{plainStart: int, plainLength: int, sourceStart: int, sourceLength: int}>
     */
    private array $segments = [];

    private int $plainLength = 0;

    /**
     * Records a run of text.
     *
     * When `$plainLength` and `$sourceLength` match, the run is literal and offsets inside it can be
     * interpolated. When they differ — an entity like `&nbsp;` is one plain character over six source
     * ones — offsets inside the run all collapse to its start, which is the honest answer.
     *
     * A `$sourceLength` of 0 marks synthetic text (the newlines injected for block boundaries): it
     * occupies plain space but no source space.
     */
    public function add(int $plainStart, int $plainLength, int $sourceStart, int $sourceLength): void
    {
        if ($plainLength <= 0) {
            return;
        }

        $this->segments[] = [
            'plainStart' => $plainStart,
            'plainLength' => $plainLength,
            'sourceStart' => $sourceStart,
            'sourceLength' => $sourceLength,
        ];

        $this->plainLength = max($this->plainLength, $plainStart + $plainLength);
    }

    /**
     * Appends a run directly after whatever is already mapped, and returns the new plain length.
     */
    public function append(int $plainLength, int $sourceStart, int $sourceLength): int
    {
        $this->add($this->plainLength, $plainLength, $sourceStart, $sourceLength);
        return $this->plainLength;
    }

    public function getPlainLength(): int
    {
        return $this->plainLength;
    }

    /**
     * Translates a plain-text offset into a source offset.
     *
     * Offsets past the end of the map clamp to the end of the last real segment, so a rule reporting
     * a position at the very end of the text still gets a usable answer instead of null.
     */
    public function toSource(int $plainOffset): int
    {
        if ($this->segments === []) {
            return 0;
        }

        $last = null;

        foreach ($this->segments as $segment) {
            // Synthetic segments have no source position of their own; never anchor to one.
            if ($segment['sourceLength'] > 0) {
                $last = $segment;
            }

            $start = $segment['plainStart'];
            $end = $start + $segment['plainLength'];

            if ($plainOffset < $start || $plainOffset >= $end) {
                continue;
            }

            if ($segment['sourceLength'] === 0) {
                // Inside injected whitespace — the nearest real source position is where it began.
                return $segment['sourceStart'];
            }

            if ($segment['plainLength'] === $segment['sourceLength']) {
                return $segment['sourceStart'] + ($plainOffset - $start);
            }

            return $segment['sourceStart'];
        }

        return $last !== null
            ? $last['sourceStart'] + $last['sourceLength']
            : 0;
    }

    /**
     * Translates a plain-text span into a source span.
     *
     * @return array{0: int, 1: int} `[sourceStart, sourceLength]`
     */
    public function toSourceRange(int $plainOffset, int $plainLength): array
    {
        $start = $this->toSource($plainOffset);

        if ($plainLength <= 0) {
            return [$start, 0];
        }

        // Map the last character of the span rather than the position after it: the offset *after*
        // a span often lands in stripped markup, which would stretch the highlight over a tag.
        $lastCharStart = $this->toSource($plainOffset + $plainLength - 1);
        $end = max($start, $lastCharStart + $this->sourceWidthAt($plainOffset + $plainLength - 1));

        return [$start, $end - $start];
    }

    /**
     * How many source characters the plain character at this offset occupies.
     */
    private function sourceWidthAt(int $plainOffset): int
    {
        foreach ($this->segments as $segment) {
            $start = $segment['plainStart'];

            if ($plainOffset < $start || $plainOffset >= $start + $segment['plainLength']) {
                continue;
            }

            if ($segment['sourceLength'] === 0) {
                return 0;
            }

            // A literal run is one-to-one; a collapsed run (an entity) is reported whole.
            return $segment['plainLength'] === $segment['sourceLength']
                ? 1
                : $segment['sourceLength'];
        }

        return 0;
    }

    /**
     * An identity map for values that are already plain text.
     */
    public static function identity(int $length): self
    {
        $map = new self();
        $map->add(0, $length, 0, $length);
        return $map;
    }
}
