<?php

declare(strict_types=1);

use justinholtweb\redpen\text\HtmlText;

describe('HtmlText::toPlain', function() {
    it('strips tags', function() {
        expect(HtmlText::toPlain('<p>Hello <strong>world</strong>.</p>')->text)
            ->toBe('Hello world.');
    });

    it('collapses runs of whitespace', function() {
        expect(HtmlText::toPlain('<p>Too    many     spaces</p>')->text)
            ->toBe('Too many spaces');
    });

    it('decodes entities', function() {
        expect(HtmlText::toPlain('<p>Second &amp; final &mdash; done</p>')->text)
            ->toBe('Second & final — done');
    });

    it('decodes numeric entities', function() {
        expect(HtmlText::toPlain('<p>Caf&#233; &#x2014; open</p>')->text)
            ->toBe('Café — open');
    });

    it('turns block boundaries into paragraph breaks', function() {
        expect(HtmlText::toPlain('<h2>Title</h2><p>Body.</p>')->text)
            ->toContain("\n");
    });

    it('does not stack breaks between adjacent blocks', function() {
        expect(HtmlText::toPlain('<p>One.</p><p>Two.</p>')->text)
            ->toBe("One.\n\nTwo.");
    });

    it('drops script bodies', function() {
        expect(HtmlText::toPlain('<p>Real.</p><script>var x = "not prose";</script><p>More.</p>')->text)
            ->not->toContain('not prose');
    });

    it('drops style bodies', function() {
        expect(HtmlText::toPlain('<style>.a { color: red; }</style><p>Real.</p>')->text)
            ->toBe('Real.');
    });

    it('ignores angle brackets inside quoted attributes', function() {
        expect(HtmlText::toPlain('<a href="/a?x=1&amp;y=2" title="a > b">Link</a>')->text)
            ->toBe('Link');
    });

    it('treats an unclosed tag at the end as text', function() {
        expect(HtmlText::toPlain('<p>Fine.</p><p>Broken <')->text)
            ->toContain('Broken');
    });

    it('handles an empty value', function() {
        $plain = HtmlText::toPlain('');

        expect($plain->text)->toBe('');
        expect($plain->isEmpty())->toBeTrue();
    });

    it('turns <br> into a single newline', function() {
        expect(HtmlText::toPlain('One<br>Two')->text)->toBe("One\nTwo");
    });
});

describe('offset mapping', function() {
    it('maps a plain offset back onto the same word in the source', function() {
        $source = '<p>We should <strong>utilize</strong> this.</p>';
        $plain = HtmlText::toPlain($source);

        $offset = strpos($plain->text, 'utilize');
        [$start, $length] = $plain->toSourceRange($offset, 7);

        expect(substr($source, $start, $length))->toBe('utilize');
    });

    it('maps across an entity without drifting', function() {
        $source = '<p>Tom &amp; Jerry ate lunch</p>';
        $plain = HtmlText::toPlain($source);

        $offset = strpos($plain->text, 'Jerry');
        [$start, $length] = $plain->toSourceRange($offset, 5);

        expect(substr($source, $start, $length))->toBe('Jerry');
    });

    it('maps a word that follows a tag boundary', function() {
        $source = '<h2>Heading</h2><p>Paragraph text here</p>';
        $plain = HtmlText::toPlain($source);

        $offset = strpos($plain->text, 'Paragraph');
        [$start, $length] = $plain->toSourceRange($offset, 9);

        expect(substr($source, $start, $length))->toBe('Paragraph');
    });

    it('does not stretch a highlight over a closing tag', function() {
        $source = '<p><em>word</em> after</p>';
        $plain = HtmlText::toPlain($source);

        $offset = strpos($plain->text, 'word');
        [$start, $length] = $plain->toSourceRange($offset, 4);

        expect(substr($source, $start, $length))->toBe('word');
    });

    it('maps every word in a mixed document back to itself', function() {
        $source = '<h2>Our Approach</h2><p>We <b>utilize</b> Github &amp; more. <a href="#">click here</a></p>';
        $plain = HtmlText::toPlain($source);

        foreach (['Approach', 'utilize', 'Github', 'click', 'here'] as $word) {
            $offset = strpos($plain->text, $word);
            [$start, $length] = $plain->toSourceRange($offset, strlen($word));

            expect(substr($source, $start, $length))->toBe($word);
        }
    });
});

describe('HtmlText::markupRanges', function() {
    it('reports tag spans', function() {
        $ranges = HtmlText::markupRanges('<p>hi</p>');

        expect($ranges)->toHaveCount(2);
        expect($ranges[0])->toBe([0, 3]);
    });

    it('reports entity spans', function() {
        $ranges = HtmlText::markupRanges('a &amp; b');

        expect($ranges)->toHaveCount(1);
        expect($ranges[0])->toBe([2, 7]);
    });

    it('detects overlap with a tag', function() {
        $html = '<p class="a  b">text</p>';
        $ranges = HtmlText::markupRanges($html);
        $doubleSpace = strpos($html, '  ');

        expect(HtmlText::overlapsMarkup($ranges, $doubleSpace, 2))->toBeTrue();
    });

    it('does not flag text outside markup', function() {
        $html = '<p>real  text</p>';
        $ranges = HtmlText::markupRanges($html);
        $doubleSpace = strpos($html, 'real  ') + 4;

        expect(HtmlText::overlapsMarkup($ranges, $doubleSpace, 2))->toBeFalse();
    });
});
