<?php

namespace Admidio\Tests\Unit\UI\Component;

use Admidio\Tests\Support\AdmidioTestCase;
use Admidio\UI\Component\CollapsibleHtml;

class CollapsibleHtmlTest extends AdmidioTestCase
{
    /**
     * @testdox Short HTML remains unchanged
     */
    public function testKeepsShortContent(): void
    {
        $html = '<p><em>Kurz</em> und vollständig.</p>';

        $this->assertSame($html, CollapsibleHtml::render($html, 200, 'details-test', 'Show more'));
    }

    /**
     * @testdox A limit of zero keeps all content visible
     */
    public function testKeepsAllContentForZeroLimit(): void
    {
        $html = '<p><em>Long content</em> that would otherwise be shortened.</p><img src="/photo.png" alt="Photo">';

        $this->assertSame($html, CollapsibleHtml::render($html, 0, 'details-test', 'Show more'));
    }

    /**
     * Verify that images and embedded videos are deferred even when all text fits in the preview.
     */
    public function testDefersMediaWhenAllTextFits(): void
    {
        $html = '<p style="background-image:url(/background.png)">Short text'
            . '<picture><source srcset="/large.png"><img src="/photo.png" alt="Photo"></picture></p>'
            . '<iframe src="/video"></iframe>';
        $rendered = CollapsibleHtml::render($html, 250, 'details-test', 'Show more');
        [$preview, $fullContent] = explode('<template>', $rendered, 2);

        $this->assertStringContainsString('Short text', $preview);
        $this->assertStringContainsString('href="#details-test"', $preview);
        $this->assertStringNotContainsString('/background.png', $preview);
        $this->assertStringNotContainsString('<img', $preview);
        $this->assertStringNotContainsString('<source', $preview);
        $this->assertStringNotContainsString('<iframe', $preview);
        $this->assertSame($html . '</template></div>', $fullContent);
    }

    /**
     * Verify that a media-only fragment still has an expansion control.
     */
    public function testDefersMediaWithoutText(): void
    {
        $html = '<video src="/video.mp4" controls></video>';
        $rendered = CollapsibleHtml::render($html, 250, 'details-test', 'Show more');

        $this->assertStringContainsString('href="#details-test"', $rendered);
        $this->assertStringContainsString('<template>' . $html . '</template>', $rendered);
    }

    /**
     * @testdox Content is cut at the last space before the character limit
     */
    public function testCutsAtLastWordBoundary(): void
    {
        $html = CollapsibleHtml::render(
            '<p>one two three four five</p>',
            19,
            'details-test',
            'Show more'
        );

        $this->assertStringContainsString('<p>one two three four <a ', $html);
        $this->assertStringContainsString(
            '<div class="collapse" id="details-test"><template><p>one two three four five</p></template></div>',
            $html
        );
        $this->assertStringNotContainsString('one two three four f<a ', $html);
    }

    /**
     * @testdox Tags do not count towards the character limit
     */
    public function testDoesNotCountHtmlTags(): void
    {
        $html = CollapsibleHtml::render(
            '<p><strong>12345</strong> 67890 next</p>',
            12,
            'details-test',
            'Show more'
        );

        $this->assertStringContainsString('<strong>12345</strong> 67890 <a ', $html);
        $this->assertStringContainsString(
            '<div class="collapse" id="details-test"><template><p><strong>12345</strong> 67890 next</p></template></div>',
            $html
        );
    }

    /**
     * @testdox The collapse link can display the show-more text before the arrows
     */
    public function testDisplaysShowMoreTextInLink(): void
    {
        $html = CollapsibleHtml::render(
            '<p>one two three four five</p>',
            12,
            'details-test',
            'Show more',
            true
        );

        $this->assertStringContainsString(
            '<a class="admidio-more-less-button ms-2" href="#details-test"',
            $html
        );
        $this->assertStringContainsString('>Show more »</a>', $html);
    }

    /**
     * @testdox The link follows inline tags but stays inside paragraphs and divs
     */
    public function testPositionsLinkAtCut(): void
    {
        $html = CollapsibleHtml::render(
            '<div><p>Hello <strong>world and friends</strong> afterwards</p></div>',
            12,
            'details-test',
            'Show more'
        );

        $strongEnd = strpos($html, '</strong>');
        $showMoreLink = strpos($html, '<a class="admidio-icon-link ms-2"');
        $paragraphEnd = strpos($html, '</p>');
        $outerDivEnd = strpos($html, '</div>');
        $collapsedContent = strpos($html, '<div class="collapse" id="details-test">');

        $this->assertNotFalse($strongEnd);
        $this->assertNotFalse($showMoreLink);
        $this->assertNotFalse($paragraphEnd);
        $this->assertNotFalse($outerDivEnd);
        $this->assertNotFalse($collapsedContent);
        $this->assertLessThan($showMoreLink, $strongEnd);
        $this->assertLessThan($paragraphEnd, $showMoreLink);
        $this->assertLessThan($outerDivEnd, $paragraphEnd);
        $this->assertLessThan($collapsedContent, $outerDivEnd);
        $this->assertStringContainsString('title="Show more"', $html);
        $this->assertStringContainsString(
            '><i class="bi bi-chevron-double-right" aria-hidden="true"></i></a>',
            $html
        );
        $this->assertStringContainsString(
            'content.replaceWith(content.content); preview.classList.add(\'d-none\');"',
            $html
        );
        $this->assertStringContainsString(
            '<div class="collapse" id="details-test"><template><div><p>Hello <strong>world and friends</strong> afterwards</p></div></template></div>',
            $html
        );
    }
}
