<?php

declare(strict_types=1);

namespace App\Service\TicketList;

use App\Service\Jira\Dto\EpicReference;
use App\Service\Jira\Dto\JiraIssue;
use App\Service\TicketList\Dto\TicketList;

/**
 * Lit des tickets sans API : export CSV de Jira (français ou anglais, « , », « ; » ou tabulation, colonnes
 * répétées pour les étiquettes, composants et versions), tableau copié depuis Jira ou Excel, ou simple liste
 * « CCS-123 Résumé » (une ligne par ticket).
 */
final class TicketListParser
{
    /** En-têtes reconnus, après normalisation (minuscules, sans accent ni « (s) »). */
    private const HEADERS = [
        'key' => ['key', 'issue key', 'issuekey', 'work item key', 'cle', 'cle de ticket', 'cle du ticket', 'cle de demande', 'cle de la demande', "cle d'incident", 'ticket'],
        'id' => ['issue id', 'work item id', 'id de ticket', 'id du ticket', 'id de demande', 'id de la demande', "id d'incident"],
        'type' => ['issue type', 'issuetype', 'work type', 'type', 't', 'type de ticket', 'type de demande', "type d'incident"],
        'summary' => ['summary', 'resume', 'titre', 'title', 'libelle'],
        'status' => ['status', 'statut', 'etat'],
        'statusCategory' => ['status category', 'categorie de statut', "categorie d'etat"],
        'priority' => ['priority', 'priorite', 'p'],
        'resolution' => ['resolution'],
        'labels' => ['label', 'labels', 'etiquette', 'etiquettes'],
        'components' => ['component', 'components', 'composant', 'composants'],
        'versions' => ['fix version', 'fix versions', 'version corrigee', 'versions corrigees', 'version de correction', 'versions de correction'],
        'epic' => ['epic link', 'epic key', 'epic', "lien d'epic", "lien d'epopee", 'lien epic', 'parent', 'parent key', 'cle parent', 'cle du parent'],
        'epicName' => ['parent summary', 'epic summary', 'resume du parent', "resume de l'epic"],
        'description' => ['description'],
        'url' => ['url'],
    ];

    private const DONE = ['termine', 'terminee', 'done', 'closed', 'close', 'clos', 'ferme', 'fermee', 'resolved', 'resolu', 'resolue', 'livre', 'livree', 'delivered', 'released', 'en production', 'mis en production', 'valide', 'validee'];
    private const OTHER_STATUSES = ['a faire', 'to do', 'todo', 'open', 'ouvert', 'ouverte', 'reopened', 'rouvert', 'reouvert', 'backlog', 'nouveau', 'new', 'en cours', 'in progress', 'en revue', 'in review', 'en recette', 'a tester', 'to test', 'en test', 'in test', 'pret', 'pret pour mep', 'bloque', 'blocked', 'en attente'];
    private const TYPES = ['bug', 'bogue', 'anomalie', 'story', 'user story', 'recit', 'task', 'tache', 'epic', 'epopee', 'evolution', 'amelioration', 'improvement', 'new feature', 'nouvelle fonctionnalite', 'incident', 'spike', 'sub-task', 'subtask', 'sous-tache'];

    private const KEY = '[A-Z][A-Z0-9_]+-\d+';
    /** Sigles qui ressemblent à une clé de ticket (« UTF-8 », « ISO-9001 »). */
    private const NOT_PROJECTS = ['UTF', 'ISO', 'SHA', 'RFC', 'TLS', 'AES', 'COVID'];

    /**
     * @param string $projectKey projet Jira attendu (clé recherchée en priorité dans une ligne)
     * @param string $baseUrl    adresse de Jira pour les liens vers les tickets (vide : pas de lien)
     * @param bool   $allDone    considère tous les tickets comme terminés
     */
    public function parse(string $content, string $projectKey, string $baseUrl = '', bool $allDone = false): TicketList
    {
        $content = self::toUtf8($content);
        if (str_starts_with($content, "PK\x03\x04") || str_starts_with($content, "\xD0\xCF\x11\xE0")) {
            throw new \InvalidArgumentException('Fichier Excel non pris en charge : exportez la recherche Jira en XML, HTML ou CSV, ou copiez les cellules du tableau et collez-les.');
        }
        $rows = $this->readTable($content);
        $ignoredLines = [];
        $rows ??= $this->readLines($content, $projectKey, $ignoredLines);

        $warnings = [];
        if ([] !== $ignoredLines) {
            $warnings[] = sprintf('%d ligne(s) ignorée(s), sans clé de ticket : %s', \count($ignoredLines), self::excerpt($ignoredLines));
        }

        /** @var array<string, array<string, mixed>> $byKey */
        $byKey = [];
        $duplicates = $subtasks = $invalid = $untitled = [];
        foreach ($rows as $row) {
            $key = strtoupper(trim((string) ($row['key'] ?? '')));
            if (1 !== preg_match('/^' . self::KEY . '$/D', $key) || \strlen($key) > 50) {
                $invalid[] = '' === $key ? (string) ($row['summary'] ?? '(vide)') : $key;
                continue;
            }
            if (isset($byKey[$key])) {
                $duplicates[] = $key;
                continue;
            }
            if (1 === preg_match('/sub-?task|sous-tache/', self::normalize((string) ($row['type'] ?? '')))) {
                $subtasks[] = $key;
                continue;
            }
            if ('' === trim((string) ($row['summary'] ?? ''))) {
                unset($row['summary']);
                $untitled[] = $key;
            }
            $byKey[$key] = $row;
        }
        foreach ([
            [$invalid, '%d ligne(s) ignorée(s), clé de ticket absente ou invalide : %s'],
            [$duplicates, '%d doublon(s) ignoré(s) : %s'],
            [$subtasks, '%d sous-tâche(s) ignorée(s) : %s'],
            [$untitled, '%d ticket(s) sans résumé : %s'],
        ] as [$keys, $message]) {
            if ([] !== $keys) {
                $warnings[] = sprintf($message, \count($keys), self::excerpt($keys));
            }
        }

        $issues = $epics = $provided = $unknownEpics = [];
        foreach ($byKey as $key => $row) {
            $key = (string) $key;
            $type = self::text($row['type'] ?? null, 100) ?? 'Ticket';
            $isEpic = \in_array(self::normalize($type), ['epic', 'epopee'], true);
            $epicKey = strtoupper((string) ($row['epic'] ?? ''));
            $epic = null;
            if ($isEpic) {
                $epic = new EpicReference($key, self::text($row['summary'] ?? null, 255) ?? $key);
            } elseif (1 === preg_match('/^' . self::KEY . '$/D', $epicKey) && \strlen($epicKey) <= 50) {
                $name = self::text($byKey[$epicKey]['summary'] ?? null, 255) ?? self::text($row['epicName'] ?? null, 255);
                if (null === $name) {
                    $unknownEpics[$epicKey] = $epicKey;
                }
                $epic = new EpicReference($epicKey, $name ?? $epicKey);
            }
            $status = self::text($row['status'] ?? null, 100);
            $category = $allDone ? 'done' : self::statusCategory($status, $row['statusCategory'] ?? null, $row['resolution'] ?? null);
            if ($allDone) {
                $status ??= 'Terminé';
                $row['status'] = $status;
            }
            $id = trim((string) ($row['id'] ?? ''));
            // Lien repris de la liste seulement s'il mène bien à ce ticket.
            $url = 1 === preg_match('#^https?://[^\s<>"\']+/browse/' . $key . '$#D', (string) ($row['url'] ?? '')) ? $row['url'] : ('' === $baseUrl ? '' : rtrim($baseUrl, '/') . '/browse/' . $key);

            $issues[] = new JiraIssue(
                id: ctype_digit($id) && \strlen($id) <= 50 ? $id : $key,
                key: $key,
                issueType: $type,
                isEpic: $isEpic,
                isSubtask: false,
                summary: self::text($row['summary'] ?? null, 500) ?? '(sans résumé)',
                description: self::text($row['description'] ?? null, 20000),
                status: $status,
                statusCategory: $category,
                priority: self::text($row['priority'] ?? null, 100),
                components: $row['components'] ?? [],
                labels: $row['labels'] ?? [],
                fixVersions: array_map(static fn (string $v) => ['id' => '', 'name' => $v], $row['versions'] ?? []),
                parentKey: $epic?->key === $key ? null : $epic?->key,
                parentIsEpic: null !== $epic && $epic->key !== $key,
                parentSummary: null,
                epicLinkKey: $epic?->key === $key ? null : $epic?->key,
                url: \strlen($url) > 500 ? '' : $url,
                updatedAt: null,
                diagnostic: ['source' => 'liste', 'resolution' => self::text($row['resolution'] ?? null, 100)],
            );
            $epics[$key] = $epic;
            $provided[$key] = array_keys($row);
        }
        if ([] !== $unknownEpics) {
            $warnings[] = sprintf('Titre inconnu pour %d Epic(s) (absents de la liste), à compléter dans l\'éditeur : %s', \count($unknownEpics), self::excerpt(array_values($unknownEpics)));
        }

        return new TicketList($issues, $epics, $provided, $warnings);
    }

    /**
     * Tableau avec une ligne d'en-tête reconnue (dans les 5 premières lignes), sinon null.
     *
     * @return list<array<string, mixed>>|null
     */
    private function readTable(string $content): ?array
    {
        $best = null;
        foreach ([',', ';', "\t"] as $delimiter) {
            $records = self::csv($content, $delimiter, 5);
            foreach ($records as $line => $record) {
                $columns = array_map(self::field(...), $record);
                $known = \count(array_filter($columns));
                if (\in_array('key', $columns, true) && $known >= 2 && $known > ($best['known'] ?? 0)) {
                    $best = ['known' => $known, 'delimiter' => $delimiter, 'line' => $line, 'columns' => $columns];
                }
            }
        }
        if (null === $best) {
            return null;
        }

        $rows = [];
        foreach (\array_slice(self::csv($content, $best['delimiter']), $best['line'] + 1) as $record) {
            $row = [];
            foreach ($best['columns'] as $i => $field) {
                if (null === $field) {
                    continue;
                }
                $value = trim((string) ($record[$i] ?? ''));
                if (\in_array($field, ['labels', 'components', 'versions'], true)) {
                    $parts = preg_split('labels' === $field ? '/[,;\s]+/u' : '/\s*[,;]\s*/u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                    $row[$field] = array_values(array_unique([...($row[$field] ?? []), ...$parts]));
                } elseif ('epic' === $field) {
                    // Plusieurs colonnes possibles (« Parent » numérique, « Parent key », « Epic Link ») : la première clé.
                    if (!isset($row['epic']) || 1 !== preg_match('/^' . self::KEY . '$/Di', $row['epic'])) {
                        $row['epic'] = $value;
                    }
                } elseif ('' === ($row[$field] ?? '')) {
                    $row[$field] = $value;
                }
            }
            if ([] !== array_filter($row, static fn ($v) => '' !== $v && [] !== $v)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * Lignes sans en-tête : clé de ticket n'importe où dans la ligne, le reste est le résumé (et, si la ligne a
     * des colonnes, le type et le statut lorsqu'ils sont reconnus).
     *
     * @param list<string> $ignored
     *
     * @return list<array<string, mixed>>
     */
    private function readLines(string $content, string $projectKey, array &$ignored): array
    {
        $rows = [];
        foreach (preg_split('/\R/u', $content) ?: [] as $line) {
            $line = trim($line);
            if ('' === $line) {
                continue;
            }
            $url = 1 === preg_match('#https?://[^\s<>"\']+/browse/' . self::KEY . '#', $line, $m) ? $m[0] : null;
            preg_match_all('/(?<![\w-])' . self::KEY . '(?![\w-])/u', $line, $m);
            $keys = array_values(array_unique(array_filter($m[0], static fn (string $k) => !\in_array(substr($k, 0, (int) strrpos($k, '-')), self::NOT_PROJECTS, true))));
            if ([] === $keys) {
                $ignored[] = $line;
                continue;
            }
            // Ligne ne contenant que des clés (« CCS-1, CCS-2 ») : un ticket par clé.
            if (\count($keys) > 1 && '' === trim(str_replace($keys, '', $line), " \t,;")) {
                foreach ($keys as $key) {
                    $rows[] = ['key' => $key];
                }
                continue;
            }
            $own = array_values(array_filter($keys, static fn (string $k) => str_starts_with($k, $projectKey . '-')));
            $row = ['key' => $own[0] ?? $keys[0]];
            if (null !== $url) {
                $line = str_replace($url, '', $line);
                if (str_ends_with($url, '/' . $row['key'])) {
                    $row['url'] = $url;
                }
            }
            $line = (string) preg_replace('/\[?(?<![\w-])' . preg_quote($row['key'], '/') . '(?![\w-])\]?/u', '', $line, 1);

            $summary = '';
            foreach (preg_split('/\t|;|\s\|\s/u', $line) ?: [] as $cell) {
                $cell = self::clean($cell);
                $normalized = self::normalize($cell);
                if (!isset($row['type']) && \in_array($normalized, self::TYPES, true)) {
                    $row['type'] = $cell;
                } elseif (!isset($row['status']) && self::isStatus($normalized)) {
                    $row['status'] = $cell;
                } elseif (mb_strlen($cell) > mb_strlen($summary)) {
                    $summary = $cell;
                }
            }
            // « Résumé (Terminé) »
            if (!isset($row['status']) && 1 === preg_match('/^(.+?)\s*[(\[]([^()\[\]]+)[)\]]$/u', $summary, $m) && self::isStatus(self::normalize($m[2]))) {
                [$summary, $row['status']] = [$m[1], $m[2]];
            }
            $row['summary'] = $summary;
            $rows[] = $row;
        }

        return $rows;
    }

    /** @return list<list<string|null>> */
    private static function csv(string $content, string $delimiter, int $limit = PHP_INT_MAX): array
    {
        $stream = fopen('php://temp', 'r+');
        \assert(false !== $stream);
        fwrite($stream, $content);
        rewind($stream);
        $records = [];
        while (\count($records) < $limit && false !== $record = fgetcsv($stream, null, $delimiter, '"', '')) {
            if ([null] !== $record) {
                $records[] = $record;
            }
        }
        fclose($stream);

        return $records;
    }

    /** Champ correspondant à un libellé d'en-tête, null si la colonne est ignorée. */
    public static function field(?string $header): ?string
    {
        $header = self::normalize((string) $header);
        // « Custom field (Epic Link) », « Champs personnalisés (Lien d'épopée) »
        if (1 === preg_match('/^(?:custom field|champs? personnalises?) \((.+)\)$/', $header, $m)) {
            $header = $m[1];
        }
        $header = trim(str_replace(['(s)', '/s'], '', $header));
        foreach (self::HEADERS as $field => $names) {
            if (\in_array($header, $names, true)) {
                return $field;
            }
        }

        return null;
    }

    private static function statusCategory(?string $status, mixed $category, mixed $resolution): ?string
    {
        $category = self::normalize((string) $category);
        if ('' !== $category) {
            return match (true) {
                \in_array($category, self::DONE, true) => 'done',
                \in_array($category, ['a faire', 'to do', 'new', 'nouveau'], true) => 'new',
                default => 'indeterminate',
            };
        }
        if (\in_array(self::normalize((string) $status), self::DONE, true)) {
            return 'done';
        }
        $resolution = self::normalize((string) $resolution);
        if ('' !== $resolution && !\in_array($resolution, ['unresolved', 'non resolu', 'non resolue'], true)) {
            return 'done';
        }

        return null === $status ? null : 'indeterminate';
    }

    private static function isStatus(string $normalized): bool
    {
        return \in_array($normalized, self::DONE, true) || \in_array($normalized, self::OTHER_STATUSES, true);
    }

    /** Retire puces, tirets, deux-points et guillemets autour d'un libellé. */
    private static function clean(string $text): string
    {
        return trim((string) preg_replace('/^[\s\-–—:|•*,."]+|[\s\-–—:|,"]+$/u', '', $text));
    }

    private static function normalize(string $text): string
    {
        $text = strtr(mb_strtolower(trim($text)), ['à' => 'a', 'â' => 'a', 'ç' => 'c', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'û' => 'u', 'ù' => 'u', '’' => "'", '_' => ' ']);

        return (string) preg_replace('/\s+/u', ' ', $text);
    }

    private static function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return '' === $value ? null : mb_substr($value, 0, $max);
    }

    /** Exports Excel (Windows-1252 ou UTF-16) et marque d'ordre des octets. */
    public static function toUtf8(string $content): string
    {
        if (str_starts_with($content, "\xFF\xFE")) {
            return mb_convert_encoding(substr($content, 2), 'UTF-8', 'UTF-16LE');
        }
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }
        if (str_starts_with($content, "PK\x03\x04") || str_starts_with($content, "\xD0\xCF\x11\xE0") || mb_check_encoding($content, 'UTF-8')) {
            return $content;
        }

        return mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
    }

    /** @param list<string> $values */
    private static function excerpt(array $values): string
    {
        $shown = array_map(static fn (string $v) => mb_strlen($v) > 60 ? mb_substr($v, 0, 59) . '…' : $v, \array_slice($values, 0, 5));

        return implode(', ', $shown) . (\count($values) > 5 ? '…' : '');
    }
}
