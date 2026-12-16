<?php

namespace justinholtweb\redpen\rules\terminology;

use justinholtweb\redpen\models\Issue;
use justinholtweb\redpen\rules\BaseRule;
use justinholtweb\redpen\text\Fragment;

/**
 * Checks that product and brand names are capitalised the way the organisation writes them.
 *
 * Not a phrase rule: it has to match case-insensitively to *find* candidates, then object only when
 * the casing is wrong. A few common technology names ship as defaults because they are near-universal
 * and get miscased constantly; anything organisation-specific goes in the profile option.
 */
class BrandCapitalizationRule extends BaseRule
{
    /**
     * Canonical spellings that are safe to assume. Keyed by lowercase form.
     */
    private const DEFAULTS = [
        'craft cms' => 'Craft CMS',
        'javascript' => 'JavaScript',
        'typescript' => 'TypeScript',
        'github' => 'GitHub',
        'gitlab' => 'GitLab',
        'wordpress' => 'WordPress',
        'youtube' => 'YouTube',
        'linkedin' => 'LinkedIn',
        'iphone' => 'iPhone',
        'ipad' => 'iPad',
        'macos' => 'macOS',
        'ios' => 'iOS',
        'php' => 'PHP',
        'mysql' => 'MySQL',
        'postgresql' => 'PostgreSQL',
        'nodejs' => 'Node.js',
        'node.js' => 'Node.js',
        'tailwind css' => 'Tailwind CSS',
    ];

    public function id(): string
    {
        return 'terminology.brand-capitalization';
    }

    public function label(): string
    {
        return 'Brand and product capitalisation';
    }

    public function description(): string
    {
        return 'Checks that names are cased the way you write them — “GitHub”, not “Github”. '
            . 'Add your own product names one per line.';
    }

    public function category(): string
    {
        return Issue::CATEGORY_TERMINOLOGY;
    }

    public function options(): array
    {
        return [
            'terms' => [
                'type' => 'multiline',
                // Editors can add to this list on production; see Profile::optionsFor().
                'liveList' => true,
                'label' => 'Canonical spellings',
                'instructions' => 'One per line, written exactly as it should appear. RedPen flags any '
                    . 'other casing of the same word.',
                'default' => '',
                'placeholder' => "Acme Widgets\nRedPen\nOAuth",
            ],
            'useDefaults' => [
                'type' => 'boolean',
                'label' => 'Include built-in technology names',
                'instructions' => 'Common names like GitHub, JavaScript and macOS.',
                'default' => true,
            ],
        ];
    }

    public function prosePartOnly(): bool
    {
        // A miscased brand name in a title or button label is just as wrong as one in a paragraph.
        return false;
    }

    public function check(Fragment $fragment, array $options = []): array
    {
        $options = $this->resolveOptions($options);
        $canonical = $this->canonicalForms($options);

        if ($canonical === []) {
            return [];
        }

        $text = $fragment->text();
        $issues = [];

        foreach ($canonical as $lower => $correct) {
            $pattern = preg_replace('/\s+/', '\s+', preg_quote((string)$lower, '/'));

            if (!preg_match_all("/\b{$pattern}\b/iu", $text, $matches, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            foreach ($matches[0] as [$match, $offset]) {
                // Whitespace inside the match may differ from the canonical form; compare loosely so
                // a name broken across a line break is not reported as a casing error.
                if ($this->normalise($match) === $this->normalise($correct)) {
                    continue;
                }

                // All-caps is how people write headings and emphasis, not a casing mistake.
                if ($this->isShoutedHeading($match, $text, $offset)) {
                    continue;
                }

                $issues[] = $this->issue(
                    message: $this->t('“{found}” should be written “{correct}”.', [
                        'found' => $match,
                        'correct' => $correct,
                    ]),
                    offset: $offset,
                    length: strlen($match),
                    suggestions: [$correct],
                    replacement: $correct,
                );
            }
        }

        // Matching walks the term list, so findings come out in term order. Sort by position, since a
        // rule's output should read in the order the reader meets it.
        usort($issues, fn(Issue $a, Issue $b) => $a->offset <=> $b->offset);

        return $issues;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, string>
     */
    private function canonicalForms(array $options): array
    {
        $terms = ($options['useDefaults'] ?? true) ? self::DEFAULTS : [];

        foreach (preg_split('/[\r\n]+/', (string)($options['terms'] ?? '')) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $terms[mb_strtolower($line)] = $line;
        }

        return $terms;
    }

    private function normalise(string $value): string
    {
        return preg_replace('/\s+/', ' ', trim($value)) ?? $value;
    }

    /**
     * Whether a match is part of an all-caps stretch, which is styling rather than a casing error.
     */
    private function isShoutedHeading(string $match, string $text, int $offset): bool
    {
        if (mb_strtoupper($match) !== $match) {
            return false;
        }

        // Look at the surrounding line: if it is uppercase throughout, this is deliberate.
        $lineStart = strrpos(substr($text, 0, $offset), "\n");
        $lineStart = $lineStart === false ? 0 : $lineStart + 1;
        $lineEnd = strpos($text, "\n", $offset);
        $line = substr($text, $lineStart, ($lineEnd === false ? strlen($text) : $lineEnd) - $lineStart);

        return mb_strtoupper($line) === $line;
    }
}
