<?php

namespace justinholtweb\redpen\extractors;

use craft\base\ElementInterface;
use craft\base\FieldInterface;
use justinholtweb\redpen\text\Fragment;

/**
 * Pulls checkable text out of a field value.
 *
 * This is the only part of RedPen that knows what a Craft field is. Everything downstream works on
 * {@see Fragment} objects, which is why the rule library needs no Craft at all.
 */
interface ExtractorInterface
{
    /**
     * Whether this extractor handles the given field.
     */
    public function supports(FieldInterface $field): bool;

    /**
     * Extracts fragments from a field's value on an element.
     *
     * `$pathPrefix` is prepended to each fragment's block path, so a field nested inside a Matrix
     * block reports as `body.2.heading` rather than just `heading`.
     *
     * @return Fragment[]
     */
    public function extract(FieldInterface $field, ElementInterface $element, string $pathPrefix = ''): array;
}
