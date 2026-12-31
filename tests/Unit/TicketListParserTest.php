<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\Jira\Dto\JiraIssue;
use App\Service\TicketList\Dto\TicketList;
use App\Service\TicketList\TicketListParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TicketListParserTest extends TestCase
{
    private function parse(string $content, bool $allDone = false, string $baseUrl = 'https://jira.interne.local/'): TicketList
    {
        return (new TicketListParser())->parse($content, 'CCS', $baseUrl, $allDone);
    }

    private function issue(TicketList $list, string $key): JiraIssue
    {
        foreach ($list->issues as $issue) {
            if ($key === $issue->key) {
                return $issue;
            }
        }
        self::fail($key . ' absent de la liste');
    }

    public function testEnglishJiraExportWithRepeatedColumnsAndMultilineDescription(): void
    {
        $csv = <<<'CSV'
            Summary,Issue key,Issue id,Issue Type,Status,Priority,Resolution,Component/s,Component/s,Labels,Labels,Fix Version/s,Description,Custom field (Epic Link)
            Recherche,CCS-1,9001,Epic,In Progress,Medium,,Back,,,,2.4.0,,
            "Filtrer, trier",CCS-2,9002,Story,Terminé,High,Done,Back,Front,ui,export,2.4.0,"Ligne 1
            Ligne ""2"", suite",CCS-1
            Sous-partie,CCS-3,9003,Sub-task,Done,Low,Done,,,,,2.4.0,,
            Bug isolé,CCS-4,9004,Bug,En recette,Low,Unresolved,,,,,2.4.0,,CCS-77
            CSV;
        $list = $this->parse($csv);

        self::assertSame(['CCS-1', 'CCS-2', 'CCS-4'], array_map(static fn ($i) => $i->key, $list->issues));
        $story = $this->issue($list, 'CCS-2');
        self::assertSame('9002', $story->id);
        self::assertSame('Filtrer, trier', $story->summary);
        self::assertSame("Ligne 1\nLigne \"2\", suite", $story->description);
        self::assertSame(['Back', 'Front'], $story->components);
        self::assertSame(['ui', 'export'], $story->labels);
        self::assertSame('done', $story->statusCategory);
        self::assertSame('https://jira.interne.local/browse/CCS-2', $story->url);
        self::assertSame('Recherche', $list->epics['CCS-2']?->name);
        self::assertSame('CCS-1', $list->epics['CCS-1']?->key, 'L\'Epic est dans sa propre section');
        self::assertSame('indeterminate', $this->issue($list, 'CCS-4')->statusCategory);
        self::assertSame('CCS-77', $list->epics['CCS-4']?->name, 'Epic absent de la liste : sa clé sert de titre');
        self::assertStringContainsString('1 sous-tâche(s)', implode("\n", $list->warnings));
        self::assertStringContainsString('CCS-77', implode("\n", $list->warnings));
    }

    public function testFrenchExportSemicolonWindows1252(): void
    {
        $csv = "Résumé;Clé de ticket;Type de ticket;État;Étiquettes;Champs personnalisés (Lien d'épopée)\r\nDate erronée;CCS-4;Bogue;Fermé;gestion-client;\r\n";
        $list = $this->parse(mb_convert_encoding($csv, 'Windows-1252', 'UTF-8'));

        self::assertCount(1, $list->issues);
        self::assertSame('Date erronée', $list->issues[0]->summary);
        self::assertSame('Bogue', $list->issues[0]->issueType);
        self::assertSame('done', $list->issues[0]->statusCategory);
        self::assertSame(['gestion-client'], $list->issues[0]->labels);
        self::assertSame([], $list->warnings);
    }

    public function testCloudExportUsesParentKeyRatherThanNumericParent(): void
    {
        $list = $this->parse("Issue key,Summary,Parent,Parent key,Parent summary\nCCS-5,Export,10500,CCS-9,Courriers\n");

        self::assertSame('CCS-9', $list->epics['CCS-5']?->key);
        self::assertSame('Courriers', $list->epics['CCS-5']?->name);
    }

    public function testTableCopiedFromBrowser(): void
    {
        $list = $this->parse("T\tKey\tSummary\tP\tStatus\nBug\tCCS-8\tErreur au calcul\tHaute\tÀ faire\n");

        self::assertSame('Erreur au calcul', $list->issues[0]->summary);
        self::assertSame('Bug', $list->issues[0]->issueType);
        self::assertSame('Haute', $list->issues[0]->priority);
    }

    /** @return iterable<string, array{string, string, string, ?string}> */
    public static function lines(): iterable
    {
        yield 'espace' => ['CCS-12 Export des contrats', 'Export des contrats', 'Ticket', null];
        yield 'puce et crochets' => ['- [CCS-12] Export des contrats', 'Export des contrats', 'Ticket', null];
        yield 'tiret' => ['CCS-12 - Export — contrats', 'Export — contrats', 'Ticket', null];
        yield 'statut entre parenthèses' => ['CCS-12 : Export (PDF) (Terminé)', 'Export (PDF)', 'Ticket', 'Terminé'];
        yield 'parenthèses ordinaires' => ['CCS-12 Export (contrats)', 'Export (contrats)', 'Ticket', null];
        yield 'colonnes' => ['CCS-12 ; Bug ; Export ; En cours', 'Export', 'Bug', 'En cours'];
        yield 'sigle avant la clé' => ['Encodage UTF-8 CCS-12', 'Encodage UTF-8', 'Ticket', null];
        yield 'autre ticket cité' => ['Suite de FIN-3 : CCS-12', 'Suite de FIN-3', 'Ticket', null];
    }

    #[DataProvider('lines')]
    public function testPlainLines(string $line, string $summary, string $type, ?string $status): void
    {
        $list = $this->parse($line);

        self::assertCount(1, $list->issues);
        self::assertSame(['CCS-12', $summary, $type, $status], [$list->issues[0]->key, $list->issues[0]->summary, $list->issues[0]->issueType, $list->issues[0]->status]);
    }

    public function testKeysOnlyDuplicatesAndUnknownLines(): void
    {
        $list = $this->parse("Contenu de la version\nCCS-1, CCS-2\nCCS-2 Déjà cité\n\nhttps://autre.jira/browse/CCS-3 Avec lien", baseUrl: '');

        self::assertSame(['CCS-1', 'CCS-2', 'CCS-3'], array_map(static fn ($i) => $i->key, $list->issues));
        self::assertSame('', $list->issues[0]->url);
        self::assertSame('https://autre.jira/browse/CCS-3', $list->issues[2]->url);
        self::assertSame('Avec lien', $list->issues[2]->summary);
        $warnings = implode("\n", $list->warnings);
        self::assertStringContainsString('Contenu de la version', $warnings);
        self::assertStringContainsString('1 doublon(s)', $warnings);
        self::assertStringContainsString('2 ticket(s) sans résumé', $warnings);
    }

    public function testAllDone(): void
    {
        $issue = $this->parse("CCS-1 Sans statut", true)->issues[0];

        self::assertSame(['Terminé', 'done'], [$issue->status, $issue->statusCategory]);
    }

    public function testEmptyListAndExcelFile(): void
    {
        self::assertSame([], $this->parse('')->issues);
        $this->expectException(\InvalidArgumentException::class);
        $this->parse("PK\x03\x04binaire");
    }
}
