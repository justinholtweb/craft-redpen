<?php

namespace justinholtweb\redpen\text;

/**
 * One checkable piece of content: the text of a single field on a single element, in one site.
 *
 * A fragment is what rules and checkers actually see. It carries no Craft objects — only the element
 * and site ids — which is what lets the whole rule engine be tested without booting an application.
 */
class Fragment
{
    public const FORMAT_HTML = 'html';
    public const FORMAT_PLAIN = 'plain';

    private ?PlainText $plain = null;

    /**
     * @param string $source The raw field value as stored.
     * @param string $format Whether `$source` is markup or plain text.
     * @param string $fieldHandle The field this came from — `title` for the element title.
     * @param string $label Human-readable field name, for messages and the panel.
     * @param string|null $blockPath Dotted path to a nested value, e.g. `body.3.heading`.
     * @param bool $prose Whether this is running prose. Slugs, codes and labels are not, so
     *                    sentence- and readability-scoped rules skip them.
     */
    public function __construct(
        public readonly string $source,
        public readonly string $format = self::FORMAT_PLAIN,
        public readonly string $fieldHandle = '',
        public readonly string $label = '',
        public readonly ?string $blockPath = null,
        public readonly ?int $elementId = null,
        public readonly ?int $siteId = null,
        public readonly string $language = 'en-US',
        public readonly bool $prose = true,
    ) {
    }

    /**
     * The plain-text rendering, converted on first use and reused after.
     */
    public function plain(): PlainText
    {
        return $this->plain ??= $this->format === self::FORMAT_HTML
            ? HtmlText::toPlain($this->source)
            : PlainText::fromPlain($this->source);
    }

    public function text(): string
    {
        return $this->plain()->text;
    }

    public function isEmpty(): bool
    {
        return $this->plain()->isEmpty();
    }

    /**
     * The path used to address this fragment in the panel: `body.3.heading` or just `title`.
     */
    public function path(): string
    {
        return $this->blockPath ?? $this->fieldHandle;
    }

    /**
     * A copy of this fragment with different source text, keeping all of its addressing.
     *
     * Used by extractors that need to split one field value into several fragments.
     */
    public function withSource(string $source, ?string $blockPath = null, ?string $label = null): self
    {
        return new self(
            source: $source,
            format: $this->format,
            fieldHandle: $this->fieldHandle,
            label: $label ?? $this->label,
            blockPath: $blockPath ?? $this->blockPath,
            elementId: $this->elementId,
            siteId: $this->siteId,
            language: $this->language,
            prose: $this->prose,
        );
    }
}
