<?php

namespace justinholtweb\redpen\extractors;

use craft\base\ElementInterface;
use craft\base\FieldInterface;
use justinholtweb\redpen\text\Fragment;
use Throwable;

/**
 * Handles rich-text fields — CKEditor, Redactor, and anything else that stores HTML.
 *
 * Matched by class name rather than by `instanceof`, deliberately: CKEditor and Redactor are separate
 * plugins, and importing their classes would make RedPen fail to load wherever they are not installed.
 */
class RichTextExtractor extends BaseExtractor
{
    /**
     * Field classes known to hold HTML.
     */
    private const RICH_TEXT_CLASSES = [
        'craft\\ckeditor\\Field',
        'craft\\redactor\\Field',
        'craft\\froala\\fields\\FroalaField',
        'verbb\\vizy\\fields\\VizyField',
    ];

    public function supports(FieldInterface $field): bool
    {
        $class = $field::class;

        foreach (self::RICH_TEXT_CLASSES as $known) {
            if ($class === $known || is_subclass_of($field, $known)) {
                return true;
            }
        }

        return false;
    }

    public function extract(FieldInterface $field, ElementInterface $element, string $pathPrefix = ''): array
    {
        $value = $this->value($field, $element);
        $html = $this->toHtml($value);

        if (!$this->isCheckable($html)) {
            return [];
        }

        return [
            $this->fragment(
                source: $html,
                field: $field,
                element: $element,
                format: Fragment::FORMAT_HTML,
                pathPrefix: $pathPrefix,
            ),
        ];
    }

    /**
     * Coerces a rich-text value to an HTML string.
     *
     * CKEditor and Redactor both return objects that stringify to their markup; Vizy returns a node
     * collection with its own renderer. Anything that cannot produce a string is skipped rather than
     * guessed at.
     */
    private function toHtml(mixed $value): ?string
    {
        if ($value === null || is_string($value)) {
            return $value;
        }

        try {
            if (is_object($value) && method_exists($value, 'getRawContent')) {
                return (string)$value->getRawContent();
            }

            if (is_object($value) && method_exists($value, 'renderHtml')) {
                return (string)$value->renderHtml();
            }

            if (is_object($value) && method_exists($value, '__toString')) {
                return (string)$value;
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }
}
