<?php

declare(strict_types=1);

namespace App\Service\ReleaseNote;

/**
 * Transforme le format de stockage Confluence en HTML simple à coller dans l'éditeur de page : les macros (ac:*)
 * n'existent pas dans un collage, elles deviennent des tableaux d'une cellule, du texte en couleur ou des titres.
 * Les templates Confluence restent ainsi la seule source de la mise en page.
 */
final class ConfluencePasteConverter
{
    private const STATUS_COLORS = ['Green' => '#006644', 'Red' => '#BF2600', 'Yellow' => '#974F0C', 'Blue' => '#0747A6', 'Purple' => '#403294', 'Grey' => '#42526E'];
    private const CALLOUT_COLORS = ['info' => '#DEEBFF', 'note' => '#FFFAE6', 'tip' => '#E3FCEF', 'warning' => '#FFEBE6'];

    public function convert(string $storage): string
    {
        $document = new \DOMDocument();
        if (!$document->loadXML('<root xmlns:ac="http://atlassian.com/content" xmlns:ri="http://atlassian.com/resource/identifier">' . $storage . '</root>', LIBXML_NONET)) {
            throw new \RuntimeException('Contenu Confluence mal formé.');
        }
        $document->encoding = 'UTF-8'; // accents en clair dans saveHTML()
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('ac', 'http://atlassian.com/content');

        // Ordre inverse du document : les macros imbriquées sont converties avant celle qui les contient.
        foreach (array_reverse(iterator_to_array($xpath->query('//ac:structured-macro') ?: [])) as $macro) {
            \assert($macro instanceof \DOMElement);
            $this->replaceMacro($document, $xpath, $macro);
        }
        foreach (iterator_to_array($xpath->query('//ac:emoticon') ?: []) as $icon) {
            \assert($icon instanceof \DOMElement);
            $icon->parentNode?->replaceChild($document->createTextNode('tick' === $icon->getAttribute('ac:name') ? '✔' : '•'), $icon);
        }
        foreach (iterator_to_array($xpath->query('//ac:*') ?: []) as $rest) {
            $rest->parentNode?->removeChild($rest);
        }

        $html = '';
        foreach ($document->documentElement?->childNodes ?? [] as $node) {
            $html .= $document->saveHTML($node);
        }

        return $html;
    }

    private function replaceMacro(\DOMDocument $document, \DOMXPath $xpath, \DOMElement $macro): void
    {
        $name = $macro->getAttribute('ac:name');
        $parameter = static fn (string $key): string => trim((string) $xpath->evaluate(sprintf('string(ac:parameter[@ac:name="%s"])', $key), $macro));
        $parent = $macro->parentNode;
        \assert(null !== $parent);

        if ('status' === $name) {
            $strong = $document->createElement('strong');
            $span = $document->createElement('span');
            $span->setAttribute('style', 'color:' . (self::STATUS_COLORS[$parameter('colour')] ?? self::STATUS_COLORS['Grey']) . ';');
            $span->appendChild($document->createTextNode('[' . $parameter('title') . ']'));
            $strong->appendChild($span);
            $parent->replaceChild($strong, $macro);

            return;
        }

        $body = $xpath->query('ac:rich-text-body', $macro);
        $body = false === $body ? null : $body->item(0);
        if (null === $body) {
            // Sommaire et autres macros sans contenu : rien d'équivalent dans un collage.
            $parent->removeChild($macro);

            return;
        }

        $table = $document->createElement('table');
        $tbody = $table->appendChild($document->createElement('tbody'));
        $background = self::CALLOUT_COLORS[$name] ?? null;
        if ('' !== $title = $parameter('title')) {
            $th = $document->createElement('th');
            $titleBackground = $parameter('titleBGColor') ?: $background;
            if (null !== $titleBackground) {
                $th->setAttribute('style', 'text-align:left;background-color:' . $titleBackground . ';');
            }
            $label = $document->createElement('span');
            if ('' !== $color = $parameter('titleColor')) {
                $label->setAttribute('style', 'color:' . $color . ';');
            }
            $label->appendChild($document->createTextNode($title));
            $th->appendChild($label);
            $tbody->appendChild($document->createElement('tr'))->appendChild($th);
        }
        $td = $document->createElement('td');
        if ('' !== $cell = $parameter('bgColor') ?: (string) $background) {
            $td->setAttribute('style', 'background-color:' . $cell . ';');
        }
        while (null !== $body->firstChild) {
            $td->appendChild($body->firstChild);
        }
        $tbody->appendChild($document->createElement('tr'))->appendChild($td);
        $parent->replaceChild($table, $macro);
    }
}
