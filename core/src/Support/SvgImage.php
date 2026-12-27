<?php

declare(strict_types=1);

namespace Modulento\Core\Support;

use DOMDocument;
use DOMElement;

/**
 * An uploaded SVG file, written anew with nothing but drawing in it. SVG is
 * a document, not a picture: it can carry scripts, event handlers, whole
 * HTML pages and references to other servers. Only known drawing elements
 * survive, and references only to a part of the file itself or to a picture
 * or font embedded in it.
 */
final class SvgImage
{
    private const NS = 'http://www.w3.org/2000/svg';
    private const XLINK = 'http://www.w3.org/1999/xlink';

    private const ELEMENTS = [
        'svg', 'g', 'defs', 'symbol', 'use', 'a', 'switch', 'title', 'desc', 'style', 'image',
        'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'text', 'tspan', 'textPath',
        'linearGradient', 'radialGradient', 'stop', 'pattern', 'clipPath', 'mask', 'marker', 'filter',
        'feBlend', 'feColorMatrix', 'feComponentTransfer', 'feComposite', 'feConvolveMatrix', 'feDiffuseLighting',
        'feDisplacementMap', 'feDistantLight', 'feDropShadow', 'feFlood', 'feFuncA', 'feFuncB', 'feFuncG', 'feFuncR',
        'feGaussianBlur', 'feMerge', 'feMergeNode', 'feMorphology', 'feOffset', 'fePointLight', 'feSpecularLighting',
        'feSpotLight', 'feTile', 'feTurbulence',
    ];

    private const EMBEDDED_PICTURE = '#^data:image/(png|jpe?g|webp|gif);base64,[A-Za-z0-9+/=\s]+$#i';

    /** Whether a file wants to be an SVG at all. */
    public static function looksLikeOne(string $content): bool
    {
        return preg_match('/^(\xEF\xBB\xBF)?\s*</', $content) === 1 && preg_match('/<svg[\s>]/i', $content) === 1;
    }

    /** The cleaned file, or null if it is none that can be read. */
    public static function clean(string $content): ?string
    {
        // Older drawing programs shorten the namespaces to entities of the file's own; the parser leaves those alone.
        if (preg_match_all('~<!ENTITY\s+(\w+)\s+"(https?://[^"<&]{1,100})"\s*>~', $content, $entities, PREG_SET_ORDER) > 0) {
            $addresses = array_column($entities, 2, 1);
            $content = (string) preg_replace_callback('/="&(\w+);"/', static fn (array $match): string => isset($addresses[$match[1]]) ? '="' . $addresses[$match[1]] . '"' : $match[0], $content, 100);
        }
        // Copied out of a page it often lacks the namespace, without which no browser draws it as a picture.
        if (preg_match('/<svg\b[^>]*\sxmlns\s*=/i', $content) !== 1) {
            $content = (string) preg_replace('/<svg\b/', '<svg xmlns="' . self::NS . '"', $content, 1);
        }

        $before = libxml_use_internal_errors(true);
        $document = new DOMDocument();
        // No entity is ever loaded from elsewhere, and none written back.
        $read = $document->loadXML($content, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($before);

        $root = $read ? $document->documentElement : null;
        if ($root === null || $root->localName !== 'svg' || $root->namespaceURI !== self::NS) {
            return null;
        }

        self::cleanElement($root);
        self::giveSize($root);
        // The root alone: leaves out the document type and anything around it.
        $clean = $document->saveXML($root);

        return is_string($clean) ? $clean : null;
    }

    private static function cleanElement(DOMElement $element): void
    {
        foreach (iterator_to_array($element->attributes) as $attribute) {
            $name = $attribute->localName;
            $value = $attribute->value;
            $keep = match (true) {
                $attribute->namespaceURI === self::XLINK, $name === 'href' => $name === 'href'
                    && (str_starts_with($value, '#') || ($element->localName === 'image' && preg_match(self::EMBEDDED_PICTURE, $value) === 1)),
                $attribute->prefix === 'xml' => $name === 'space',
                default => (string) $attribute->namespaceURI === '' && stripos($name, 'on') !== 0,
            };
            if (!$keep) {
                $element->removeAttributeNode($attribute);
            } elseif ($name !== 'href' && self::css($value) !== $value) {
                $attribute->value = htmlspecialchars(self::css($value), ENT_XML1);
            }
        }

        if ($element->localName === 'style') {
            $css = self::css($element->textContent);
            $element->textContent = $css;

            return;
        }

        foreach (iterator_to_array($element->childNodes) as $child) {
            if ($child instanceof DOMElement) {
                if ($child->namespaceURI === self::NS && in_array($child->localName, self::ELEMENTS, true)) {
                    self::cleanElement($child);
                } else {
                    $element->removeChild($child);
                }
            } elseif (!in_array($child->nodeType, [XML_TEXT_NODE, XML_CDATA_SECTION_NODE], true)) {
                $element->removeChild($child);
            }
        }
    }

    /** Styles without anything that is fetched from elsewhere. */
    private static function css(string $css): string
    {
        if (!str_contains($css, '@') && !str_contains($css, '\\') && stripos($css, 'url') === false) {
            return $css;
        }
        // An escape could spell what is looked for below in another way.
        $css = str_replace('\\', '', (string) preg_replace('#/\*.*?\*/#s', '', $css));
        $css = (string) preg_replace('/@import\b[^;]*;?/i', '', $css);

        return (string) preg_replace_callback(
            '/url\(\s*(["\']?)(.*?)\1\s*\)/is',
            static fn (array $match): string => preg_match('~^(#|data:(font/|application/(x-)?font|image/(png|jpe?g|webp|gif)))~i', $match[2]) === 1 ? $match[0] : 'none',
            $css
        );
    }

    /** Without a size of its own a browser guesses one, and gets the shape of a logo wrong. */
    private static function giveSize(DOMElement $root): void
    {
        $box = preg_split('/[\s,]+/', trim($root->getAttribute('viewBox'))) ?: [];
        if (count($box) !== 4 || !is_numeric($box[2]) || !is_numeric($box[3]) || $box[2] <= 0 || $box[3] <= 0) {
            return;
        }
        foreach (['width', 'height'] as $name) {
            $value = trim($root->getAttribute($name));
            if ($value === '' || str_ends_with($value, '%') || $value === 'auto') {
                $root->setAttribute('width', $box[2]);
                $root->setAttribute('height', $box[3]);

                return;
            }
        }
    }
}
