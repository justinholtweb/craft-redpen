<?php

namespace justinholtweb\redpen\extractors;

use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\elements\db\ElementQueryInterface;
use craft\fields\Matrix;
use justinholtweb\redpen\Plugin;
use Throwable;

/**
 * Handles Matrix fields by walking each block's own fields.
 *
 * Most of a modern Craft site's copy lives inside Matrix, so an editorial tool that stops at the top
 * level checks almost nothing. Blocks are addressed by position — `body.2.heading` — which is what the
 * review panel needs to scroll to the right block.
 *
 * Recursion is depth-limited. Nested Matrix is legal in Craft 5, and a field layout that (however
 * accidentally) refers back to itself would otherwise recurse until the request dies.
 */
class MatrixExtractor extends BaseExtractor
{
    private const MAX_DEPTH = 5;

    public function __construct(
        private readonly int $depth = 0,
    ) {
    }

    public function supports(FieldInterface $field): bool
    {
        return $field instanceof Matrix;
    }

    public function extract(FieldInterface $field, ElementInterface $element, string $pathPrefix = ''): array
    {
        if ($this->depth >= self::MAX_DEPTH) {
            return [];
        }

        $blocks = $this->blocks($field, $element);
        $fragments = [];

        foreach ($blocks as $index => $block) {
            $layout = $block->getFieldLayout();

            if ($layout === null) {
                continue;
            }

            // Position in the block list, not the block id: the panel scrolls to the nth block, and
            // an unsaved block has no id at all.
            $blockPrefix = $pathPrefix . $field->handle . '.' . $index . '.';

            foreach ($layout->getCustomFields() as $blockField) {
                $extractor = Plugin::getInstance()->extractors->forField($blockField, $this->depth + 1);

                if ($extractor === null) {
                    continue;
                }

                foreach ($extractor->extract($blockField, $block, $blockPrefix) as $fragment) {
                    $fragments[] = $fragment;
                }
            }
        }

        return $fragments;
    }

    /**
     * The blocks to walk, as a plain list.
     *
     * @return ElementInterface[]
     */
    private function blocks(FieldInterface $field, ElementInterface $element): array
    {
        try {
            $value = $element->getFieldValue($field->handle);

            if ($value instanceof ElementQueryInterface) {
                // Blocks are entries in Craft 5. `status(null)` matters: a disabled block still holds
                // copy an editor will want flagged before it goes live.
                return $value->status(null)->limit(null)->all();
            }

            if (is_iterable($value)) {
                return is_array($value) ? array_values($value) : iterator_to_array($value, false);
            }
        } catch (Throwable) {
            return [];
        }

        return [];
    }
}
