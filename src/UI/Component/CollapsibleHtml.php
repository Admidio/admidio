<?php

namespace Admidio\UI\Component;

/**
 * Render long HTML content with a Bootstrap link that reveals the remaining content.
 */
final class CollapsibleHtml
{
    /**
     * Limit HTML by visible characters and defer embedded media until the reader expands it.
     * HTML tags do not count towards the limit. Inline elements are closed before the link;
     * enclosing paragraph and div elements are closed afterwards.
     *
     * @param string $html HTML already safe for output that should be shortened.
     * @param int $maxCharacters Maximum preview length. A value of 0 shows all content immediately, including media.
     * @param string $collapseId Unique HTML id for the collapsible full content.
     * @param string $showMoreText Text for the link title and accessible label.
     * @param bool $showLinkText Whether to display the show-more text with arrows or use an icon-only link.
     * @return string Original HTML or markup containing a shortened preview and the collapsible full content.
     */
    public static function render(
        string $html,
        int $maxCharacters,
        string $collapseId,
        string $showMoreText,
        bool $showLinkText = false
    ): string {
        if ($html === '' || $maxCharacters <= 0) {
            return $html;
        }

        $document = new \DOMDocument();
        $previousUseInternalErrors = libxml_use_internal_errors(true);
        $document->loadHTML(
            '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body><div id="admidio-html-split-root">'
            . $html . '</div></body></html>',
            LIBXML_NOERROR | LIBXML_NOWARNING
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previousUseInternalErrors);

        $root = $document->getElementById('admidio-html-split-root');
        if ($root === null) {
            return $html;
        }

        $xpath = new \DOMXPath($document);
        $media = $xpath->query(
            './/img | .//picture | .//iframe | .//video | .//audio | .//object | .//embed | .//svg',
            $root
        );
        $hasMedia = $media->length > 0;
        foreach ($media as $element) {
            $element->parentNode->removeChild($element);
        }
        foreach ($xpath->query('.//*[@style or @background]', $root) as $element) {
            if ($element->hasAttribute('background')) {
                $element->removeAttribute('background');
                $hasMedia = true;
            }
            if (preg_match('/url\s*\(/i', $element->getAttribute('style')) === 1) {
                $element->removeAttribute('style');
                $hasMedia = true;
            }
        }

        $visibleCharacters = preg_split('//u', $root->textContent, -1, PREG_SPLIT_NO_EMPTY);
        $isTruncated = is_array($visibleCharacters) && count($visibleCharacters) > $maxCharacters;
        if (!$isTruncated && !$hasMedia) {
            return $html;
        }

        $cutLength = is_array($visibleCharacters) ? count($visibleCharacters) : 0;
        if ($isTruncated) {
            $cutLength = $maxCharacters;
            for ($index = $maxCharacters - 1; $index > 0; --$index) {
                if (preg_match('/\s/u', $visibleCharacters[$index]) === 1) {
                    $cutLength = $index;
                    break;
                }
            }
        }

        $preview = self::renderPreviewChildren($root, $cutLength);

        $encodedId = htmlspecialchars($collapseId, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        $encodedShowMoreText = htmlspecialchars($showMoreText, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        $linkClass = $showLinkText ? 'admidio-more-less-button' : 'admidio-icon-link';
        $linkContent = $showLinkText
            ? $encodedShowMoreText . ' »'
            : '<i class="bi bi-chevron-double-right" aria-hidden="true"></i>';
        $showMoreLink = ' <a class="' . $linkClass . ' ms-2" href="#' . $encodedId
            . '" data-bs-toggle="collapse" aria-expanded="false" aria-controls="' . $encodedId
            . '" title="' . $encodedShowMoreText . '" aria-label="' . $encodedShowMoreText
            . '" onclick="const preview = this.closest(\'.admidio-collapsible-html-preview\');'
            . ' const content = preview.nextElementSibling.firstElementChild;'
            . ' content.replaceWith(content.content); preview.classList.add(\'d-none\');">'
            . $linkContent . '</a>';

        $preview = preg_replace_callback(
            '/((?:\s*<\/(?:p|div)>)+\s*)$/i',
            static fn (array $matches): string => $showMoreLink . $matches[1],
            $preview,
            1,
            $replacementCount
        );
        if ($replacementCount === 0) {
            $preview .= $showMoreLink;
        }

        return '<div class="admidio-collapsible-html-preview">' . $preview . '</div>'
            . '<div class="collapse" id="' . $encodedId . '"><template>' . $html . '</template></div>';
    }

    /**
     * Serialize the child nodes up to the preview's visible character limit.
     *
     * @param \DOMElement $element Parent of the nodes to serialize.
     * @param int $remaining Number of visible characters still available in the preview.
     */
    private static function renderPreviewChildren(\DOMElement $element, int &$remaining): string
    {
        $preview = '';
        foreach ($element->childNodes as $child) {
            if ($remaining === 0) {
                break;
            }
            $preview .= self::renderPreviewNode($child, $remaining);
        }

        return $preview;
    }

    /**
     * Serialize the part of a DOM node that fits in the preview.
     *
     * @param \DOMNode $node Node to serialize for the preview.
     * @param int $remaining Number of visible characters still available in the preview.
     */
    private static function renderPreviewNode(\DOMNode $node, int &$remaining): string
    {
        if ($node instanceof \DOMText) {
            $text = $node->nodeValue;
            $textLength = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);

            if ($textLength <= $remaining) {
                $remaining -= $textLength;
                return self::encodeText($text);
            }

            $previewText = function_exists('mb_substr')
                ? mb_substr($text, 0, $remaining, 'UTF-8')
                : substr($text, 0, $remaining);
            $remaining = 0;

            return self::encodeText($previewText);
        }

        if (!$node instanceof \DOMElement) {
            return '';
        }

        $tag = strtolower($node->tagName);
        if (in_array($tag, array('area', 'br', 'col', 'hr', 'input', 'param', 'wbr'), true)) {
            return self::openingTag($node);
        }

        $preview = self::renderPreviewChildren($node, $remaining);
        return $preview === '' ? '' : self::openingTag($node) . $preview . '</' . $node->tagName . '>';
    }

    /**
     * Create an opening HTML tag including its encoded attributes.
     *
     * @param \DOMElement $element Element whose opening tag should be created.
     * @return string Serialized opening tag.
     */
    private static function openingTag(\DOMElement $element): string
    {
        $attributes = '';
        foreach ($element->attributes as $attribute) {
            $attributes .= ' ' . $attribute->nodeName . '="'
                . htmlspecialchars($attribute->nodeValue, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8') . '"';
        }

        return '<' . $element->tagName . $attributes . '>';
    }

    /**
     * Encode a DOM text node for safe insertion into the generated HTML.
     *
     * @param string $text Plain text from a DOM text node.
     * @return string HTML-encoded text.
     */
    private static function encodeText(string $text): string
    {
        return htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
