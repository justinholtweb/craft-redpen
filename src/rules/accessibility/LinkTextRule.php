<?php

namespace justinholtweb\redpen\rules\accessibility;

use justinholtweb\redpen\models\Issue;
use justinholtweb\redpen\rules\BaseRule;
use justinholtweb\redpen\text\Fragment;

/**
 * Flags link text that tells a screen-reader user nothing.
 *
 * Assistive technology can list a page's links out of context, so "click here" five times over is
 * genuinely unusable. Also catches bare URLs used as link text, empty links, and `href="#"`.
 */
class LinkTextRule extends BaseRule
{
    /**
     * Link text that carries no information on its own.
     */
    private const AMBIGUOUS = [
        'click here', 'here', 'this', 'this link', 'link', 'read more', 'more', 'learn more',
        'find out more', 'see more', 'details', 'this page', 'download', 'continue', 'go',
        'more info', 'more information', 'info', 'submit', 'view', 'open', '>', '»', '→',
    ];

    public function id(): string
    {
        return 'accessibility.link-text';
    }

    public function label(): string
    {
        return 'Link text';
    }

    public function description(): string
    {
        return 'Flags links whose text means nothing out of context — “click here”, “read more” — plus '
            . 'empty links, bare URLs as link text, and links that go nowhere.';
    }

    public function category(): string
    {
        return Issue::CATEGORY_ACCESSIBILITY;
    }

    public function worksInSourceSpace(): bool
    {
        return true;
    }

    public function prosePartOnly(): bool
    {
        return false;
    }

    public function check(Fragment $fragment, array $options = []): array
    {
        if ($fragment->format !== Fragment::FORMAT_HTML) {
            return [];
        }

        $html = $fragment->source;
        $issues = [];

        // Non-greedy body, so nested markup inside the link is captured but the next link is not.
        if (!preg_match_all('/<a\b([^>]*)>(.*?)<\/a>/is', $html, $matches, PREG_OFFSET_CAPTURE)) {
            return [];
        }

        foreach ($matches[0] as $i => [$full, $offset]) {
            $attributes = $matches[1][$i][0];
            $inner = $matches[2][$i][0];

            $text = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($inner), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
            $href = $this->attribute($attributes, 'href');

            // An image-only link carries its description in the image's alt; ImageAltRule owns that.
            if ($text === '' && preg_match('/<img\b/i', $inner)) {
                continue;
            }

            if ($text === '') {
                $issues[] = $this->issue(
                    message: $this->t('This link has no text, so it cannot be read out or tabbed to meaningfully.'),
                    offset: $offset,
                    length: strlen($full),
                );
                continue;
            }

            if (in_array(mb_strtolower($text), self::AMBIGUOUS, true)) {
                $issues[] = $this->issue(
                    message: $this->t('“{text}” does not describe where the link goes. Say what is on the other side.', [
                        'text' => $text,
                    ]),
                    offset: $offset,
                    length: strlen($full),
                );
                continue;
            }

            // A pasted URL as link text is read out character by character.
            if (preg_match('#^(?:https?://|www\.)\S+$#i', $text)) {
                $issues[] = $this->issue(
                    message: $this->t('This link uses a raw URL as its text. Use a description instead.'),
                    offset: $offset,
                    length: strlen($full),
                );
                continue;
            }

            if ($href === null || in_array(trim($href), ['', '#'], true)) {
                $issues[] = $this->issue(
                    message: $this->t('“{text}” is a link with no destination.', ['text' => $text]),
                    offset: $offset,
                    length: strlen($full),
                );
            }
        }

        return $issues;
    }

    private function attribute(string $attributes, string $name): ?string
    {
        $pattern = '/\b' . preg_quote($name, '/') . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i';

        if (!preg_match($pattern, $attributes, $match)) {
            return null;
        }

        foreach ([1, 2, 3] as $group) {
            if (isset($match[$group]) && $match[$group] !== '') {
                return html_entity_decode($match[$group], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }

        return '';
    }
}
