<?php

declare(strict_types=1);

namespace App\Service\ReleaseNote;

use App\Service\ReleaseNote\Design\DesignSystem;

/**
 * Transforme l'aperçu web d'une release note (templates/render/web) en HTML à coller dans une page Confluence.
 * L'éditeur ne garde ni les classes ni les blocs mis en forme en CSS, seulement les tableaux (fond des cellules), les
 * titres et la couleur du texte : bandeaux, compteurs, cartes et encadrés deviennent donc des tableaux. Jamais de
 * tableau dans un tableau : les encadrés d'une carte sont des lignes de cette carte.
 */
final class PreviewPasteConverter
{
    private const BOXES = [
        'rn-box-info' => DesignSystem::STATES['info']['soft'],
        'rn-box-action' => DesignSystem::STATES['action']['soft'],
        'rn-box-warning' => DesignSystem::STATES['danger']['soft'],
        'rn-box-success' => DesignSystem::STATES['success']['soft'],
    ];
    private const WHITE = '#FFFFFF';
    private const CELL = 'border:1px solid ' . DesignSystem::BRAND['border'] . ';padding:8px 12px;text-align:left;vertical-align:top;';

    public function convert(string $web): string
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true); // libxml ne connaît pas les balises HTML 5 (article, section…)
        $document->loadHTML('<?xml encoding="UTF-8"><html><body>' . $web . '</body></html>', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $document->encoding = 'UTF-8'; // accents en clair dans saveHTML()
        $xpath = new \DOMXPath($document);

        foreach ($this->all($xpath, '//text()[normalize-space() = "" and not(ancestor::p or ancestor::li or ancestor::td or ancestor::span)]') as $blank) {
            $blank->parentNode?->removeChild($blank);
        }
        $this->inlineStyles($document, $xpath);
        $this->hero($document, $xpath);
        foreach ($this->elements($xpath, 'rn-summary') as $summary) {
            $cells = array_map(fn (\DOMElement $item) => $this->cell($document, [$this->paragraph($document, $item, $this->categoryColor($item, 'accent'))], $this->categoryColor($item, 'soft')), $this->elements($xpath, 'rn-summary-item', $summary));
            $this->replace($summary, [] === $cells ? null : $this->table($document, [$cells]));
        }
        foreach ($this->elements($xpath, 'rn-card') as $card) {
            $this->replace($card, $this->table($document, $this->cardRows($document, $xpath, $card)));
        }
        foreach ($this->elements($xpath, 'rn-box') as $box) {
            $this->replace($box, $this->table($document, [[$this->boxCell($document, $box)]]));
        }
        foreach ($this->elements($xpath, 'rn-footer') as $footer) {
            $this->replace($footer, $this->table($document, [[$this->cell($document, [$this->paragraph($document, $footer, self::WHITE)], DesignSystem::BRAND['primaryStrong'])]]));
        }

        foreach ($this->all($xpath, '//article | //section | //header | //div') as $block) {
            $this->unwrap($block);
        }
        foreach ($this->all($xpath, '//@class | //@target | //@rel') as $attribute) {
            \assert($attribute instanceof \DOMAttr);
            $attribute->ownerElement?->removeAttributeNode($attribute);
        }
        // Un paragraphe vide entre deux tableaux voisins : Confluence les accolerait sinon.
        foreach ($this->all($xpath, '//table') as $table) {
            \assert($table instanceof \DOMElement);
            $table->setAttribute('style', 'width:100%;border-collapse:collapse;');
            if ('table' === $table->nextSibling?->nodeName) {
                $table->parentNode?->insertBefore($document->createElement('p', "\u{00A0}"), $table->nextSibling);
            }
        }

        $html = '';
        foreach ($document->getElementsByTagName('body')->item(0)->childNodes ?? [] as $node) {
            $html .= $document->saveHTML($node);
        }

        return trim($html);
    }

    /** Titres, statuts et en-têtes de tableau : couleurs en ligne. */
    private function inlineStyles(\DOMDocument $document, \DOMXPath $xpath): void
    {
        foreach ($this->elements($xpath, 'rn-status') as $status) {
            $category = DesignSystem::CATEGORIES[$this->has($status, 'is-done') ? 'feature' : 'technical'];
            $strong = $document->createElement('strong');
            $span = $document->createElement('span', '');
            $span->setAttribute('style', sprintf('color:%s;background-color:%s;', $category['accent'], $category['soft']));
            $span->appendChild($document->createTextNode(mb_strtoupper(trim($status->textContent))));
            $strong->appendChild($span);
            $this->replace($status, $strong);
        }
        foreach ($this->all($xpath, '//th') as $th) {
            \assert($th instanceof \DOMElement);
            $this->background($th, DesignSystem::BRAND['primarySoft']);
        }
        foreach ($this->all($xpath, '//td') as $td) {
            \assert($td instanceof \DOMElement);
            $td->setAttribute('style', self::CELL);
        }
        foreach ($this->elements($xpath, 'rn-group-title') as $title) {
            $title->setAttribute('style', 'border-bottom:2px solid ' . DesignSystem::BRAND['primary'] . ';');
        }
        foreach ($this->all($xpath, '//h4 | //div[contains(concat(" ", @class, " "), " rn-box-title ")]') as $title) {
            \assert($title instanceof \DOMElement);
            $this->replace($title, $this->paragraph($document, $title, null, 'strong'));
        }
        foreach ($this->elements($xpath, 'rn-audience') as $audience) {
            $this->replace($audience, $this->paragraph($document, $audience, DesignSystem::BRAND['muted'], 'em'));
        }
    }

    /** Bandeau : titre sur fond vert, puis une cellule blanche par étiquette (version, date…). */
    private function hero(\DOMDocument $document, \DOMXPath $xpath): void
    {
        foreach ($this->elements($xpath, 'rn-hero') as $hero) {
            $chips = array_map(fn (\DOMElement $chip) => $this->cell($document, [$this->paragraph($document, $chip, null, 'strong')], self::WHITE), $this->elements($xpath, 'rn-chip', $hero));
            $content = array_map(fn (\DOMElement $kicker) => $this->paragraph($document, $kicker, DesignSystem::BRAND['primarySoft'], 'strong'), $this->elements($xpath, 'rn-kicker', $hero));
            foreach ($hero->getElementsByTagName('h1') as $title) {
                $content[] = $heading = $document->createElement('h1');
                $this->moveChildren($title, $heading->appendChild($this->colored($document, self::WHITE)));
            }
            $band = $this->cell($document, $content, DesignSystem::BRAND['primary']);
            if (\count($chips) > 1) {
                $band->setAttribute('colspan', (string) \count($chips));
            }
            $this->replace($hero, $this->table($document, [] === $chips ? [[$band]] : [[$band], $chips]));
        }
    }

    /** @return list<list<\DOMElement>> contenu de la carte et encadrés, une ligne chacun */
    private function cardRows(\DOMDocument $document, \DOMXPath $xpath, \DOMElement $card): array
    {
        foreach ($this->all($xpath, './/div[not(contains(concat(" ", @class, " "), " rn-box "))]', $card) as $div) {
            $this->unwrap($div);
        }
        $rows = $content = [];
        foreach (iterator_to_array($card->childNodes) as $node) {
            if (!$node instanceof \DOMElement || !$this->has($node, 'rn-box')) {
                $content[] = $node;
                continue;
            }
            if ([] !== $content) {
                $rows[] = [$this->cell($document, $content, self::WHITE)];
                $content = [];
            }
            $rows[] = [$this->boxCell($document, $node)];
        }
        if ([] !== $content || [] === $rows) {
            $rows[] = [$this->cell($document, $content, self::WHITE)];
        }

        return $rows;
    }

    private function boxCell(\DOMDocument $document, \DOMElement $box): \DOMElement
    {
        $color = DesignSystem::BRAND['background'];
        foreach (self::BOXES as $class => $soft) {
            if ($this->has($box, $class)) {
                $color = $soft;
            }
        }

        return $this->cell($document, iterator_to_array($box->childNodes), $color);
    }

    private function categoryColor(\DOMElement $element, string $tone): string
    {
        foreach (DesignSystem::CATEGORIES as $name => $colors) {
            if ($this->has($element, 'rn-cat-' . $name)) {
                return $colors[$tone];
            }
        }

        return DesignSystem::CATEGORIES['technical'][$tone];
    }

    /** @param list<list<\DOMElement>> $rows */
    private function table(\DOMDocument $document, array $rows): \DOMElement
    {
        $table = $document->createElement('table');
        $tbody = $table->appendChild($document->createElement('tbody'));
        foreach ($rows as $cells) {
            $tr = $tbody->appendChild($document->createElement('tr'));
            foreach ($cells as $cell) {
                $tr->appendChild($cell);
            }
        }

        return $table;
    }

    /** @param array<\DOMNode> $content */
    private function cell(\DOMDocument $document, array $content, string $color): \DOMElement
    {
        $td = $document->createElement('td');
        $this->background($td, $color);
        foreach ($content as $node) {
            $td->appendChild($node);
        }

        return $td;
    }

    /** Fond de cellule : style, et attributs propres à Confluence Data Center puis Cloud. */
    private function background(\DOMElement $cell, string $color): void
    {
        $cell->setAttribute('data-highlight-colour', $color);
        $cell->setAttribute('data-cell-background', $color);
        $cell->setAttribute('style', 'background-color:' . $color . ';' . self::CELL);
    }

    /** Contenu de $source dans un paragraphe, en gras ou en italique ($tag) et en couleur au besoin. */
    private function paragraph(\DOMDocument $document, \DOMElement $source, ?string $color, ?string $tag = null): \DOMElement
    {
        $paragraph = $target = $document->createElement('p');
        if (null !== $tag) {
            $target = $target->appendChild($document->createElement($tag));
        }
        if (null !== $color) {
            $target = $target->appendChild($this->colored($document, $color));
        }
        $this->moveChildren($source, $target);

        return $paragraph;
    }

    private function colored(\DOMDocument $document, string $color): \DOMElement
    {
        $span = $document->createElement('span');
        $span->setAttribute('style', 'color:' . $color . ';');

        return $span;
    }

    private function moveChildren(\DOMNode $from, \DOMNode $to): void
    {
        while (null !== $from->firstChild) {
            $to->appendChild($from->firstChild);
        }
        // Espaces d'indentation du template en début et en fin de contenu.
        if ($to->firstChild instanceof \DOMText) {
            $to->firstChild->data = ltrim($to->firstChild->data);
        }
        if ($to->lastChild instanceof \DOMText) {
            $to->lastChild->data = rtrim($to->lastChild->data);
        }
    }

    private function replace(\DOMNode $old, ?\DOMNode $new): void
    {
        null === $new ? $old->parentNode?->removeChild($old) : $old->parentNode?->replaceChild($new, $old);
    }

    private function unwrap(\DOMNode $block): void
    {
        while (null !== $block->firstChild) {
            $block->parentNode?->insertBefore($block->firstChild, $block);
        }
        $block->parentNode?->removeChild($block);
    }

    private function has(\DOMElement $element, string $class): bool
    {
        return \in_array($class, explode(' ', $element->getAttribute('class')), true);
    }

    /** @return list<\DOMElement> */
    private function elements(\DOMXPath $xpath, string $class, ?\DOMNode $context = null): array
    {
        return array_values(array_filter($this->all($xpath, sprintf('.//*[contains(concat(" ", @class, " "), " %s ")]', $class), $context), static fn (\DOMNode $n) => $n instanceof \DOMElement));
    }

    /** @return list<\DOMNode> */
    private function all(\DOMXPath $xpath, string $query, ?\DOMNode $context = null): array
    {
        $nodes = $xpath->query($query, $context);

        return false === $nodes ? [] : iterator_to_array($nodes, false);
    }
}
