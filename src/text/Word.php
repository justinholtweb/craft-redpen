<?php

namespace justinholtweb\redpen\text;

/**
 * One word, and where it starts in the text it was tokenised out of.
 */
class Word
{
    public function __construct(
        public readonly string $text,
        public readonly int $offset,
    ) {
    }

    public function length(): int
    {
        return strlen($this->text);
    }

    public function lower(): string
    {
        return mb_strtolower($this->text);
    }

    public function syllables(): int
    {
        return Words::syllables($this->text);
    }

    /**
     * Whether the word is capitalised in the ordinary way (`Craft`, not `CRAFT` or `craft`).
     */
    public function isCapitalized(): bool
    {
        return $this->text !== '' && mb_strtoupper(mb_substr($this->text, 0, 1)) === mb_substr($this->text, 0, 1);
    }

    public function isAllCaps(): bool
    {
        return $this->text !== ''
            && mb_strtoupper($this->text) === $this->text
            && preg_match('/\p{L}/u', $this->text) === 1;
    }
}
