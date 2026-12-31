<?php

declare(strict_types=1);

namespace App\Service\TicketList;

/**
 * Convertit les exports XML (flux RSS) et HTML (tableau des résultats, page imprimable enregistrée) de Jira en
 * tableau texte avec en-têtes, lu ensuite par TicketListParser. L'utilisateur voit et peut corriger ce tableau, bien
 * plus léger que l'export d'origine (commentaires, champs personnalisés).
 */
final class JiraExportConverter
{
    /** Colonnes produites, dans l'ordre : en-têtes reconnus par TicketListParser. */
    private const COLUMNS = [
        'key' => 'Clé', 'type' => 'Type', 'summary' => 'Résumé', 'status' => 'Statut', 'statusCategory' => 'Catégorie de statut',
        'priority' => 'Priorité', 'resolution' => 'Résolution', 'labels' => 'Étiquettes', 'components' => 'Composants',
        'versions' => 'Version corrigée', 'epic' => 'Epic Link', 'epicName' => 'Résumé du parent', 'url' => 'URL', 'description' => 'Description',
    ];
    private const KEY = '/(?<![\w-])[A-Z][A-Z0-9_]+-\d+(?![\w-])/';
    private const DESCRIPTION_MAX = 1000;

    /**
     * @return array{content: string, warnings: list<string>} contenu inchangé s'il ne s'agit ni de XML ni de HTML
     *
     * @throws \InvalidArgumentException fichier reconnu mais sans ticket lisible
     */
    public function convert(string $content): array
    {
        $start = ltrim($content);
        if (str_starts_with($start, '%PDF')) {
            throw new \InvalidArgumentException('Fichier PDF non pris en charge : dans Jira, choisissez l\'export XML (ou HTML), ou enregistrez la page imprimable au format HTML.');
        }
        if (!str_starts_with($start, '<')) {
            return ['content' => $content, 'warnings' => []];
        }
        $warnings = [];
        $rows = 1 === preg_match('/<rss[\s>]/i', substr($start, 0, 5000))
            ? $this->readXml($start, $warnings)
            : $this->readHtml($start);
        if ([] === $rows) {
            throw new \InvalidArgumentException('Aucun ticket trouvé dans ce fichier : utilisez l\'export XML ou HTML de la recherche Jira (et non la page d\'un tableau de bord ou de connexion).');
        }

        return ['content' => $this->toTable($this->resolveEpics($rows, $warnings)), 'warnings' => $warnings];
    }

    /**
     * @param list<string> $warnings
     *
     * @return list<array<string, mixed>>
     */
    private function readXml(string $xml, array &$warnings): array
    {
        if (1 === preg_match('/<!DOCTYPE|<!ENTITY/i', substr($xml, 0, 5000))) {
            throw new \InvalidArgumentException('Fichier XML refusé : il contient une déclaration DOCTYPE, absente des exports Jira.');
        }
        // Contenu déjà converti en UTF-8 : l'encodage déclaré n'est plus valable. Caractères de contrôle interdits en XML.
        $xml = (string) preg_replace(['/^<\?xml[^>]*\?>/', '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '/&#(?:x0*(?:[0-8bcef]|1[0-9a-f])|0*(?:[0-8]|1[124-9]|2\d|3[01]));/i'], '', $xml);
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $ok = $document->loadXML(ltrim($xml), LIBXML_NONET | LIBXML_PARSEHUGE);
        $error = libxml_get_last_error();
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$ok) {
            throw new \InvalidArgumentException(sprintf('Fichier XML illisible ou incomplet%s. Refaites l\'export.', $error instanceof \LibXMLError ? sprintf(' (ligne %d)', $error->line) : ''));
        }
        $xpath = new \DOMXPath($document);

        $range = self::nodes($xpath, '/rss/channel/issue')[0] ?? null;
        if (null !== $range && (int) $range->getAttribute('total') > (int) $range->getAttribute('end')) {
            $warnings[] = sprintf('Export incomplet : %d ticket(s) sur %d. Jira a limité l\'export, affinez la recherche ou exportez en plusieurs fois.', (int) $range->getAttribute('end') - (int) $range->getAttribute('start'), (int) $range->getAttribute('total'));
        }

        $rows = [];
        foreach (self::nodes($xpath, '/rss/channel/item') as $item) {
            $text = static fn (string $path): string => self::line((string) $xpath->evaluate('string(' . $path . ')', $item));
            $list = static fn (string $path): array => array_values(array_filter(array_map(static fn (\DOMElement $n) => self::line($n->textContent), self::nodes($xpath, $path, $item)), static fn (string $v) => '' !== $v));
            $rows[] = [
                'key' => $text('key'),
                'type' => $text('type'),
                'summary' => $text('summary'),
                'status' => $text('status'),
                'statusCategory' => ['done' => 'Terminé', 'new' => 'À faire', 'indeterminate' => 'En cours'][$text('statusCategory/@key')] ?? '',
                'priority' => $text('priority'),
                'resolution' => $text('resolution'),
                'labels' => $list('labels/label'),
                'components' => $list('component'),
                'versions' => $list('fixVersion'),
                'epic' => $text('customfields/customfield[contains(@key, "gh-epic-link")]/customfieldvalues/customfieldvalue'),
                'parent' => $text('parent'),
                'epicLabel' => $text('customfields/customfield[contains(@key, "gh-epic-label")]/customfieldvalues/customfieldvalue'),
                'url' => $text('link'),
                'description' => self::htmlToLine((string) $xpath->evaluate('string(description)', $item)),
            ];
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    private function readHtml(string $html): array
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        // Accents en entités : l'encodage déclaré dans la page n'intervient plus.
        $document->loadHTML(mb_encode_numericentity($html, [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8'), LIBXML_NONET | LIBXML_PARSEHUGE);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new \DOMXPath($document);

        $rows = [];
        foreach (self::nodes($xpath, '//table') as $table) {
            $columns = null;
            foreach (self::nodes($xpath, './tr|./thead/tr|./tbody/tr', $table) as $tr) {
                $cells = self::nodes($xpath, './th|./td', $tr);
                $header = array_map(self::column(...), $cells);
                if (\in_array('key', $header, true) && \count(array_filter($header)) >= 2) {
                    $columns = $header; // répété à chaque page dans certaines vues imprimables
                    continue;
                }
                if (null !== $columns && null !== $row = $this->htmlRow($xpath, $tr, $cells, $columns)) {
                    $rows[] = $row;
                }
            }
        }

        return $rows;
    }

    /**
     * @param list<\DOMElement>  $cells
     * @param list<string|null> $columns
     *
     * @return array<string, mixed>|null
     */
    private function htmlRow(\DOMXPath $xpath, \DOMElement $tr, array $cells, array $columns): ?array
    {
        $row = ['key' => $tr->getAttribute('data-issuekey')];
        foreach ($columns as $i => $field) {
            $cell = $cells[$i] ?? null;
            if (null === $field || null === $cell) {
                continue;
            }
            $value = self::line($cell->textContent);
            if ('' === $value) {
                // Type et priorité affichés par une icône.
                $value = self::line((string) $xpath->evaluate('string(.//img/@alt)', $cell)) ?: self::line((string) $xpath->evaluate('string(.//img/@title)', $cell));
            }
            $href = '';
            foreach (self::nodes($xpath, './/a[contains(@href, "/browse/")]', $cell) as $link) {
                $href = $link->getAttribute('href'); // le dernier : une sous-tâche affiche d'abord son parent
            }
            switch ($field) {
                case 'key':
                    preg_match_all(self::KEY, $value, $m);
                    $row['key'] = $row['key'] ?: (string) end($m[0]);
                    $row['url'] = $href;
                    break;
                case 'summary':
                    $links = self::nodes($xpath, './/a[contains(@href, "/browse/")]', $cell);
                    $row['summary'] = \count($links) > 1 ? self::line(end($links)->textContent) : $value;
                    break;
                case 'epic':
                    $key = 1 === preg_match(self::KEY, $value, $m) || 1 === preg_match(self::KEY, $href, $m) ? $m[0] : '';
                    if ('' === ($row['epic'] ?? '')) {
                        $row['epic'] = $key;
                        $name = trim(str_replace($key, '', $value), " \t:-–");
                        $row['epicName'] = ($row['epicName'] ?? '') ?: $name;
                    }
                    break;
                case 'labels':
                case 'components':
                case 'versions':
                    $row[$field] = preg_split('labels' === $field ? '/[,;\s]+/u' : '/\s*[,;]\s*/u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                    break;
                case 'description':
                    $row['description'] = $value;
                    break;
                default:
                    $row[$field] = ($row[$field] ?? '') ?: $value;
            }
        }

        return '' === $row['key'] ? null : $row;
    }

    /** Champ d'une cellule d'en-tête : identifiant Jira (data-id, classe « headerrow-… »), sinon libellé. */
    private static function column(\DOMElement $cell): ?string
    {
        $id = strtolower($cell->getAttribute('data-id'));
        if ('' === $id && 1 === preg_match('/headerrow-(\w+)/', $cell->getAttribute('class'), $m)) {
            $id = strtolower($m[1]);
        }

        return ['issuekey' => 'key', 'issuetype' => 'type', 'fixversions' => 'versions', 'statuscategory' => 'statusCategory'][$id]
            ?? TicketListParser::field(self::line($cell->textContent));
    }

    /**
     * Epic de chaque ticket : lien d'Epic, sinon parent. Un ticket dont le parent, présent dans la liste, n'est pas un
     * Epic est une sous-tâche, quel que soit le nom de son type.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<string>               $warnings
     *
     * @return list<array<string, mixed>>
     */
    private function resolveEpics(array $rows, array &$warnings): array
    {
        $isEpic = $byName = [];
        foreach ($rows as $row) {
            $isEpic[$row['key']] = \in_array(mb_strtolower((string) ($row['type'] ?? '')), ['epic', 'épopée', 'épic'], true);
            if ($isEpic[$row['key']]) {
                foreach (['summary', 'epicLabel'] as $field) {
                    if ('' !== $name = mb_strtolower((string) ($row[$field] ?? ''))) {
                        $byName[$name] ??= $row['key'];
                    }
                }
            }
        }
        $unknown = [];
        foreach ($rows as &$row) {
            $parent = (string) ($row['parent'] ?? '');
            if ('' === ($row['epic'] ?? '')) {
                $row['epic'] = $parent;
            }
            if ('' !== $row['epic'] && false === ($isEpic[$row['epic']] ?? null)) {
                $row['type'] = 'Sub-task';
            }
            // Export HTML : l'Epic peut n'être affiché que par son nom.
            $name = (string) ($row['epicName'] ?? '');
            if ('' === $row['epic'] && '' !== $name) {
                $row['epic'] = $byName[mb_strtolower($name)] ?? '';
                if ('' === $row['epic']) {
                    $unknown[$name] = $name;
                }
            }
        }
        unset($row);
        if ([] !== $unknown) {
            $warnings[] = sprintf('Epic affiché sans sa clé, tickets regroupés par étiquette ou par type : %s. L\'export XML évite ce cas.', implode(', ', \array_slice($unknown, 0, 5)));
        }

        return $rows;
    }

    /** @param list<array<string, mixed>> $rows */
    private function toTable(array $rows): string
    {
        $used = array_filter(self::COLUMNS, static function (string $field) use ($rows): bool {
            foreach ($rows as $row) {
                if (!\in_array($row[$field] ?? '', ['', []], true)) {
                    return true;
                }
            }

            return false;
        }, ARRAY_FILTER_USE_KEY);
        $stream = fopen('php://temp', 'r+');
        \assert(false !== $stream);
        fputcsv($stream, array_values($used), ';', '"', '');
        foreach ($rows as $row) {
            fputcsv($stream, array_map(static fn (string $field) => \is_array($row[$field] ?? '') ? implode(', ', $row[$field]) : (string) ($row[$field] ?? ''), array_keys($used)), ';', '"', '');
        }
        rewind($stream);
        $table = (string) stream_get_contents($stream);
        fclose($stream);

        return $table;
    }

    /** @return list<\DOMElement> */
    private static function nodes(\DOMXPath $xpath, string $path, ?\DOMNode $context = null): array
    {
        $nodes = $xpath->query($path, $context);

        return false === $nodes ? [] : array_values(array_filter(iterator_to_array($nodes), static fn ($n) => $n instanceof \DOMElement));
    }

    private static function htmlToLine(string $html): string
    {
        $text = html_entity_decode(strip_tags((string) preg_replace('#<(?:br|/p|/li|/tr|/h\d|/div)\b[^>]*>#i', ' $0', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return mb_substr(self::line($text), 0, self::DESCRIPTION_MAX);
    }

    private static function line(string $text): string
    {
        return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $text));
    }
}
