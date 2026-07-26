<?php

namespace justinholtweb\redpen\text;

/**
 * One sentence, and where it starts in the text it was split out of.
 */
class Sentence
{
    /** @var Word[]|null */
    private ?array $words = null;

    public function __construct(
        public readonly string $text,
        public readonly int $offset,
    ) {
    }

    /**
     * @return Word[]
     */
    public function words(): array
    {
        return $this->words ??= Words::split($this->text, $this->offset);
    }

    public function wordCount(): int
    {
        return count($this->words());
    }

    public function length(): int
    {
        return strlen($this->text);
    }

    /**
     * Whether this looks like a heading or list label rather than a sentence.
     *
     * Sentence-scoped rules — length, passive voice, readability — should leave these alone, since a
     * heading legitimately has no verb and no terminator.
     */
    public function isFragmentary(): bool
    {
        return !preg_match('/[.!?]$/', $this->text) && $this->wordCount() <= 8;
    }
}
