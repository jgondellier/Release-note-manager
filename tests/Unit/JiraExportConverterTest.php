<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\Jira\Dto\JiraIssue;
use App\Service\TicketList\Dto\TicketList;
use App\Service\TicketList\JiraExportConverter;
use App\Service\TicketList\TicketListParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JiraExportConverterTest extends TestCase
{
    private static function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__ . '/../Fixtures/jira/' . $name);
    }

    /** @return array{TicketList, array<string, JiraIssue>, list<string>} */
    private function read(string $content): array
    {
        $converted = (new JiraExportConverter())->convert(TicketListParser::toUtf8($content));
        $list = (new TicketListParser())->parse($converted['content'], 'CCS');
        $issues = [];
        foreach ($list->issues as $issue) {
            $issues[$issue->key] = $issue;
        }

        return [$list, $issues, $converted['warnings']];
    }

    public function testXmlExport(): void
    {
        [$list, $issues, $warnings] = $this->read(self::fixture('export.xml'));

        self::assertSame(['CCS-101', 'CCS-102', 'CCS-103', 'CCS-105', 'CCS-107'], array_keys($issues), 'La sous-tâche CCS-104 est reconnue par son parent');
        self::assertSame([], $warnings);
        $story = $issues['CCS-102'];
        self::assertSame('Filtrer ; trier les "contrats"', $story->summary);
        self::assertSame('Filtre & tri par statut', $story->description);
        self::assertSame(['Recetté PO', 'done'], [$story->status, $story->statusCategory], 'Statut personnalisé : la catégorie de Jira fait foi');
        self::assertSame([['ui', 'export'], ['Back', 'Front'], 'Haute'], [$story->labels, $story->components, $story->priority]);
        self::assertSame('https://jira.interne.local/browse/CCS-102', $story->url);
        self::assertSame('Recherche de contrats', $list->epics['CCS-102']?->name);
        self::assertSame('CCS-101', $list->epics['CCS-103']?->key, 'Epic donné par le parent');
        self::assertSame('indeterminate', $issues['CCS-103']->statusCategory);
        self::assertNull($list->epics['CCS-105']);
    }

    public function testHtmlExport(): void
    {
        [$list, $issues, $warnings] = $this->read(self::fixture('export.html'));

        self::assertSame(['CCS-101', 'CCS-102', 'CCS-105'], array_keys($issues));
        self::assertSame(['Story', 'Filtrer les contrats archivés', 'Haute', 'done'], [$issues['CCS-102']->issueType, $issues['CCS-102']->summary, $issues['CCS-102']->priority, $issues['CCS-102']->statusCategory]);
        self::assertSame(['ui', 'export'], $issues['CCS-102']->labels);
        self::assertSame('CCS-101', $list->epics['CCS-102']?->key);
        self::assertNull($list->epics['CCS-105']);
        self::assertStringContainsString('Autre sujet', implode("\n", $warnings));
        self::assertStringContainsString('1 sous-tâche(s)', implode("\n", $list->warnings));
    }

    public function testHtmlInWindows1252(): void
    {
        [, $issues] = $this->read(mb_convert_encoding(str_replace('—', '-', self::fixture('export.html')), 'Windows-1252', 'UTF-8'));
        self::assertSame('Date erronée', $issues['CCS-105']->summary);
    }

    public function testTruncatedXmlExportIsReported(): void
    {
        [, , $warnings] = $this->read(str_replace('total="6"', 'total="250"', self::fixture('export.xml')));
        self::assertStringContainsString('6 ticket(s) sur 250', implode("\n", $warnings));
    }

    public function testOtherContentIsUnchanged(): void
    {
        self::assertSame(['content' => "CCS-1 Résumé\n", 'warnings' => []], (new JiraExportConverter())->convert("CCS-1 Résumé\n"));
    }

    #[DataProvider('invalidFiles')]
    public function testInvalidFiles(string $content, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        (new JiraExportConverter())->convert($content);
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidFiles(): iterable
    {
        yield 'PDF' => ['%PDF-1.4', 'PDF non pris en charge'];
        yield 'page de connexion' => ['<!DOCTYPE html><html><body>Connexion</body></html>', 'Aucun ticket trouvé'];
        yield 'XML tronqué' => [substr(self::fixture('export.xml'), 0, 900), 'illisible ou incomplet'];
        yield 'entité externe' => ['<?xml version="1.0"?><!DOCTYPE rss [<!ENTITY x SYSTEM "file:///etc/passwd">]><rss><channel><item><key>CCS-1</key><summary>&x;</summary></item></channel></rss>', 'DOCTYPE'];
    }
}
