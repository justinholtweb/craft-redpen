<?php

namespace justinholtweb\redpen\extractors;

use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\fields\Table;
use justinholtweb\redpen\text\Fragment;

/**
 * Handles Table fields, checking each text cell.
 *
 * Cells are addressed `specs.2.description` — row index, then column handle — so a finding points at
 * one cell rather than the whole table. Cells are labels far more often than prose, so they are marked
 * non-prose.
 */
class TableExtractor extends BaseExtractor
{
    public function supports(FieldInterface $field): bool
    {
        return $field instanceof Table;
    }

    public function extract(FieldInterface $field, ElementInterface $element, string $pathPrefix = ''): array
    {
        $rows = $this->value($field, $element);

        if (!is_array($rows)) {
            return [];
        }

        /** @var Table $field */
        $columns = $field->columns ?? [];
        $fragments = [];

        foreach ($rows as $rowIndex => $row) {
            if (!is_array($row)) {
                continue;
            }

            foreach ($row as $columnKey => $cell) {
                if (!$this->isCheckable($cell)) {
                    continue;
                }

                if (!$this->isTextColumn($columns, (string)$columnKey)) {
                    continue;
                }

                $heading = $this->columnHeading($columns, (string)$columnKey);

                $fragments[] = $this->fragment(
                    source: (string)$cell,
                    field: $field,
                    element: $element,
                    format: Fragment::FORMAT_PLAIN,
                    pathPrefix: $pathPrefix,
                    subPath: $rowIndex . '.' . $columnKey,
                    label: $field->name . ' — ' . $heading . ' (row ' . ((int)$rowIndex + 1) . ')',
                    prose: false,
                );
            }
        }

        return $fragments;
    }

    /**
     * Whether a column holds text worth checking.
     *
     * Number, date, checkbox, colour and select columns have nothing editorial to say, and running
     * spelling rules over them produces only noise.
     *
     * @param array<string, mixed> $columns
     */
    private function isTextColumn(array $columns, string $key): bool
    {
        $type = $this->columnProperty($columns, $key, 'type');

        // An unknown column type is treated as text: better to check something harmless than to
        // silently skip a column because a Craft release renamed a type.
        return $type === null || in_array($type, ['singleline', 'multiline', 'heading'], true);
    }

    /**
     * @param array<string, mixed> $columns
     */
    private function columnHeading(array $columns, string $key): string
    {
        return $this->columnProperty($columns, $key, 'heading') ?? $key;
    }

    /**
     * Reads a property off a column definition, whichever way the field keys its columns.
     *
     * Table columns are keyed by id (`col1`) but rows may be keyed by the column's handle, so both
     * are tried.
     *
     * @param array<string, mixed> $columns
     */
    private function columnProperty(array $columns, string $key, string $property): ?string
    {
        $column = $columns[$key] ?? null;

        if ($column === null) {
            foreach ($columns as $candidate) {
                if (is_array($candidate) && ($candidate['handle'] ?? null) === $key) {
                    $column = $candidate;
                    break;
                }
            }
        }

        if (!is_array($column)) {
            return null;
        }

        $value = $column[$property] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
