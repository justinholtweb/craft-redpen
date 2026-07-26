<?php

namespace justinholtweb\redpen\rules\accessibility;

use justinholtweb\redpen\models\Issue;
use justinholtweb\redpen\rules\BaseRule;
use justinholtweb\redpen\text\Fragment;

/**
 * Flags images in rich text with no alt attribute, or with a useless one.
 *
 * A missing alt is an accessibility failure with legal weight in a lot of jurisdictions, so this ships
 * on and at warning. An explicitly empty `alt=""` is *correct* for decorative images and is left alone.
 */
class ImageAltRule extends BaseRule
{
    /**
     * Alt text that is technically present and practically worthless.
     */
    private const USELESS = [
        'image', 'img', 'photo', 'picture', 'pic', 'graphic', 'icon', 'logo', 'untitled',
        'placeholder', 'screenshot', 'banner', 'spacer', 'alt', 'alt text', 'todo', 'tbd',
    ];

    public function id(): string
    {
        return 'accessibility.image-alt';
    }

    public function label(): string
    {
        return 'Image alt text';
    }

    public function description(): string
    {
        return 'Flags images with no alt attribute, or alt text that describes nothing — “image”, '
            . '“photo”, a bare filename. Decorative images with alt="" are left alone.';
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

        if (!preg_match_all('/<img\b[^>]*>/i', $html, $matches, PREG_OFFSET_CAPTURE)) {
            return [];
        }

        foreach ($matches[0] as [$tag, $offset]) {
            $alt = $this->attribute($tag, 'alt');

            if ($alt === null) {
                $issues[] = $this->issue(
                    message: $this->t('This image has no alt attribute. Describe it, or use alt="" if it is decorative.'),
                    offset: $offset,
                    length: strlen($tag),
                );
                continue;
            }

            $trimmed = trim($alt);

            // alt="" is the correct, deliberate marking for a decorative image.
            if ($trimmed === '') {
                continue;
            }

            if (in_array(strtolower($trimmed), self::USELESS, true)) {
                $issues[] = $this->issue(
                    message: $this->t('Alt text “{alt}” does not describe the image.', ['alt' => $trimmed]),
                    offset: $offset,
                    length: strlen($tag),
                );
                continue;
            }

            // A filename in the alt attribute means someone let the CMS fill it in.
            if (preg_match('/\.(?:jpe?g|png|gif|webp|avif|svg)$/i', $trimmed)) {
                $issues[] = $this->issue(
                    message: $this->t('Alt text “{alt}” is a filename, not a description.', ['alt' => $trimmed]),
                    offset: $offset,
                    length: strlen($tag),
                );
            }
        }

        return $issues;
    }

    /**
     * Reads an attribute out of a tag string, or null if it is absent.
     *
     * Returns '' for a present-but-empty attribute, which is a meaningful distinction here.
     */
    private function attribute(string $tag, string $name): ?string
    {
        $pattern = '/\b' . preg_quote($name, '/') . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i';

        if (!preg_match($pattern, $tag, $match)) {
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
