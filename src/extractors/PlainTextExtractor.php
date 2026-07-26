<?php

namespace justinholtweb\redpen\extractors;

use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\fields\PlainText;
use justinholtweb\redpen\text\Fragment;

/**
 * Handles Plain Text fields.
 *
 * Single-line plain text fields are usually labels, codes, headings and CTA copy rather than prose, so
 * they are marked non-prose and sentence-scoped rules skip them. Multi-line fields are treated as prose.
 */
class PlainTextExtractor extends BaseExtractor
{
    public function supports(FieldInterface $field): bool
    {
        return $field instanceof PlainText;
    }

    public function extract(FieldInterface $field, ElementInterface $element, string $pathPrefix = ''): array
    {
        $value = $this->value($field, $element);

        if (!$this->isCheckable($value)) {
            return [];
        }

        return [
            $this->fragment(
                source: (string)$value,
                field: $field,
                element: $element,
                format: Fragment::FORMAT_PLAIN,
                pathPrefix: $pathPrefix,
                prose: $this->isProse($field, (string)$value),
            ),
        ];
    }

    /**
     * Whether the value reads as running prose.
     *
     * A one-line field holding a few words is a label; the same field holding two sentences is copy.
     * Judging by the value rather than only the field's `multiline` setting catches both.
     */
    private function isProse(FieldInterface $field, string $value): bool
    {
        /** @var PlainText $field */
        if ($field->multiline) {
            return true;
        }

        return str_contains($value, '. ') || str_word_count($value) > 12;
    }
}
