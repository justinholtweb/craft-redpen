<?php

namespace justinholtweb\redpen\rules\structure;

use justinholtweb\redpen\models\Issue;
use justinholtweb\redpen\rules\BaseRule;
use justinholtweb\redpen\text\Fragment;

/**
 * Checks that headings in rich text descend one level at a time, and flags empty or duplicated ones.
 *
 * Skipping from H2 to H4 breaks the document outline screen readers and search engines both rely on.
 *
 * The starting level is configurable, because a rich-text field is a *fragment* of a page: the entry
 * title is usually the H1, so a body field's top heading is normally an H2.
 */
class HeadingHierarchyRule extends BaseRule
{
    public function id(): string
    {
        return 'structure.heading-hierarchy';
    }

    public function label(): string
    {
        return 'Heading hierarchy';
    }

    public function description(): string
    {
        return 'Flags headings that skip a level, are empty, or repeat an earlier heading — all of '
            . 'which break the outline assistive technology reads.';
    }

    public function category(): string
    {
        return Issue::CATEGORY_STRUCTURE;
    }

    public function worksInSourceSpace(): bool
    {
        return true;
    }

    public function prosePartOnly(): bool
    {
        return false;
    }

    public function options(): array
    {
        return [
            'topLevel' => [
                'type' => 'number',
                'label' => 'Expected top heading level',
                'instructions' => 'The highest level a heading in this field should use. Usually 2, '
                    . 'since the entry title is the page’s H1.',
                'default' => 2,
                'min' => 1,
                'max' => 6,
            ],
            'allowH1' => [
                'type' => 'boolean',
                'label' => 'Allow H1 in content',
                'instructions' => 'Off by default — a page should have exactly one H1, and it is the title.',
                'default' => false,
            ],
        ];
    }

    public function check(Fragment $fragment, array $options = []): array
    {
        if ($fragment->format !== Fragment::FORMAT_HTML) {
            return [];
        }

        $options = $this->resolveOptions($options);
        $topLevel = max(1, min(6, (int)($options['topLevel'] ?? 2)));
        $allowH1 = (bool)($options['allowH1'] ?? false);

        if (!preg_match_all('/<h([1-6])\b[^>]*>(.*?)<\/h\1>/is', $fragment->source, $matches, PREG_OFFSET_CAPTURE)) {
            return [];
        }

        $issues = [];
        $previous = null;
        $seen = [];

        foreach ($matches[0] as $i => [$full, $offset]) {
            $level = (int)$matches[1][$i][0];
            $text = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($matches[2][$i][0]), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');

            if ($text === '') {
                $issues[] = $this->issue(
                    message: $this->t('This H{level} is empty.', ['level' => $level]),
                    offset: $offset,
                    length: strlen($full),
                );
                // An empty heading tells us nothing about the intended outline, so it does not
                // become the baseline for the next one.
                continue;
            }

            if ($level === 1 && !$allowH1) {
                $issues[] = $this->issue(
                    message: $this->t('“{text}” is an H1. The page title is already the H1 — start at H{top}.', [
                        'text' => $text,
                        'top' => $topLevel,
                    ]),
                    offset: $offset,
                    length: strlen($full),
                );
            } elseif ($previous === null && $level > $topLevel) {
                $issues[] = $this->issue(
                    message: $this->t('The first heading is an H{level}, but this field should start at H{top}.', [
                        'level' => $level,
                        'top' => $topLevel,
                    ]),
                    offset: $offset,
                    length: strlen($full),
                );
            } elseif ($previous !== null && $level > $previous + 1) {
                $issues[] = $this->issue(
                    message: $this->t('“{text}” jumps from H{previous} to H{level}. Go one level at a time.', [
                        'text' => $text,
                        'previous' => $previous,
                        'level' => $level,
                    ]),
                    offset: $offset,
                    length: strlen($full),
                );
            }

            $key = mb_strtolower($text);

            if (isset($seen[$key])) {
                $issues[] = $this->issue(
                    message: $this->t('“{text}” repeats an earlier heading, which makes the outline ambiguous.', [
                        'text' => $text,
                    ]),
                    offset: $offset,
                    length: strlen($full),
                    severity: Issue::SEVERITY_NOTICE,
                );
            }

            $seen[$key] = true;
            $previous = $level;
        }

        return $issues;
    }
}
