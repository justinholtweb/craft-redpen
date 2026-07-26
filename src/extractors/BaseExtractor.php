<?php

namespace justinholtweb\redpen\extractors;

use craft\base\ElementInterface;
use craft\base\FieldInterface;
use justinholtweb\redpen\text\Fragment;
use Throwable;

/**
 * Shared plumbing for extractors: safe value reading and fragment construction.
 */
abstract class BaseExtractor implements ExtractorInterface
{
    /**
     * Reads a field's value off an element without letting a broken field abort the whole review.
     */
    protected function value(FieldInterface $field, ElementInterface $element): mixed
    {
        try {
            return $element->getFieldValue($field->handle);
        } catch (Throwable) {
            // A field whose value cannot be read has nothing to check. Missing plugins and orphaned
            // field layouts both land here, and neither should stop the rest of the entry.
            return null;
        }
    }

    /**
     * Builds a fragment carrying this element's identity.
     */
    protected function fragment(
        string $source,
        FieldInterface $field,
        ElementInterface $element,
        string $format = Fragment::FORMAT_PLAIN,
        string $pathPrefix = '',
        ?string $subPath = null,
        ?string $label = null,
        bool $prose = true,
    ): Fragment {
        $path = $pathPrefix . $field->handle . ($subPath !== null ? '.' . $subPath : '');

        return new Fragment(
            source: $source,
            format: $format,
            fieldHandle: $field->handle,
            label: $label ?? $field->name,
            blockPath: $path,
            elementId: $element->id,
            siteId: $element->siteId,
            language: $this->languageFor($element),
            prose: $prose,
        );
    }

    /**
     * The language tag to check this element's content against.
     */
    protected function languageFor(ElementInterface $element): string
    {
        try {
            return $element->getSite()->language;
        } catch (Throwable) {
            return 'en-US';
        }
    }

    /**
     * Whether a value is worth checking at all.
     */
    protected function isCheckable(mixed $value): bool
    {
        return is_string($value) && trim(strip_tags($value)) !== '';
    }
}
