<?php

namespace justinholtweb\redpen\services;

use craft\base\Component;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use justinholtweb\redpen\events\RegisterExtractorsEvent;
use justinholtweb\redpen\extractors\ExtractorInterface;
use justinholtweb\redpen\extractors\MatrixExtractor;
use justinholtweb\redpen\extractors\PlainTextExtractor;
use justinholtweb\redpen\extractors\RichTextExtractor;
use justinholtweb\redpen\extractors\TableExtractor;
use justinholtweb\redpen\text\Fragment;
use Throwable;

/**
 * Turns an element into the list of text fragments RedPen should check.
 *
 * This is the boundary between Craft and the rule engine: everything above it deals in elements and
 * fields, everything below it deals in fragments.
 */
class Extractors extends Component
{
    /**
     * @event RegisterExtractorsEvent Fired when the extractor set is assembled.
     */
    public const EVENT_REGISTER_EXTRACTORS = 'registerExtractors';

    /** @var ExtractorInterface[]|null */
    private ?array $extractors = null;

    /**
     * @return ExtractorInterface[]
     */
    public function all(): array
    {
        if ($this->extractors !== null) {
            return $this->extractors;
        }

        $event = new RegisterExtractorsEvent([
            'extractors' => [
                new RichTextExtractor(),
                new PlainTextExtractor(),
                new MatrixExtractor(),
                new TableExtractor(),
            ],
        ]);

        $this->trigger(self::EVENT_REGISTER_EXTRACTORS, $event);

        return $this->extractors = array_values(array_filter(
            $event->extractors,
            fn($extractor) => $extractor instanceof ExtractorInterface,
        ));
    }

    /**
     * The extractor that handles a field, or null if none does.
     *
     * `$depth` exists for Matrix: a nested Matrix needs a fresh extractor carrying the current depth,
     * so the recursion limit is real rather than advisory.
     */
    public function forField(FieldInterface $field, int $depth = 0): ?ExtractorInterface
    {
        foreach ($this->all() as $extractor) {
            if (!$extractor->supports($field)) {
                continue;
            }

            if ($extractor instanceof MatrixExtractor && $depth > 0) {
                return new MatrixExtractor($depth);
            }

            return $extractor;
        }

        return null;
    }

    /**
     * Every checkable fragment on an element, including its title.
     *
     * @return Fragment[]
     */
    public function forElement(ElementInterface $element): array
    {
        $fragments = [];

        if (($title = $this->titleFragment($element)) !== null) {
            $fragments[] = $title;
        }

        $layout = $this->fieldLayout($element);

        if ($layout === null) {
            return $fragments;
        }

        foreach ($layout->getCustomFields() as $field) {
            $extractor = $this->forField($field);

            if ($extractor === null) {
                continue;
            }

            try {
                foreach ($extractor->extract($field, $element) as $fragment) {
                    $fragments[] = $fragment;
                }
            } catch (Throwable) {
                // One unreadable field must not cost the editor every other finding on the entry.
                continue;
            }
        }

        return $fragments;
    }

    /**
     * The element title as a fragment.
     *
     * Titles are where miscased brand names and typos are most visible and most expensive, so they are
     * always checked — but they are not prose, so sentence and readability rules leave them alone.
     */
    private function titleFragment(ElementInterface $element): ?Fragment
    {
        $title = (string)($element->title ?? '');

        if (trim($title) === '') {
            return null;
        }

        return new Fragment(
            source: $title,
            format: Fragment::FORMAT_PLAIN,
            fieldHandle: 'title',
            label: 'Title',
            blockPath: 'title',
            elementId: $element->id,
            siteId: $element->siteId,
            language: $this->languageFor($element),
            prose: false,
        );
    }

    private function fieldLayout(ElementInterface $element): ?\craft\models\FieldLayout
    {
        try {
            return $element->getFieldLayout();
        } catch (Throwable) {
            return null;
        }
    }

    private function languageFor(ElementInterface $element): string
    {
        try {
            return $element->getSite()->language;
        } catch (Throwable) {
            return 'en-US';
        }
    }

    public function reset(): void
    {
        $this->extractors = null;
    }
}
