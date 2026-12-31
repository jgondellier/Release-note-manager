<?php

declare(strict_types=1);

namespace App\Service\ReleaseNote\Dto;

use App\Entity\JiraTicket;
use App\Entity\Project;
use App\Entity\Release;
use App\Enum\PublicationFormat;

/**
 * Modèle de vue d'une release note pour un format : partagé par l'aperçu web et le rendu Confluence.
 */
final class ReleaseNoteView
{
    /**
     * @param list<SectionView>                       $sections
     * @param list<array{label: string, url: string}> $links
     * @param list<array{title: string, text: string}> $actions
     * @param array<string, int>                      $categoryStats nombre de tickets par catégorie (feature, fix…), selon le type de chaque ticket
     * @param array<string, list<array{ticket: JiraTicket, subject: string}>> $ticketsByCategory tickets de la liste, avec le titre de leur section
     * @param list<string>                            $warnings    avertissements éditoriaux (affichés dans l'éditeur uniquement)
     */
    public function __construct(
        public readonly PublicationFormat $format,
        public readonly Release $release,
        public readonly Project $project,
        public readonly string $title,
        public readonly ?string $intro,
        public readonly array $sections,
        public readonly array $links,
        public readonly array $actions,
        public readonly array $categoryStats,
        public readonly array $ticketsByCategory,
        public readonly ?string $jiraVersionUrl,
        public readonly array $warnings,
    ) {
    }

    /** @return array<string, list<SectionView>> sections regroupées par catégorie (ordre d'affichage conservé) */
    public function sectionsByCategory(): array
    {
        $groups = [];
        foreach ($this->sections as $view) {
            $groups[$view->category->value][] = $view;
        }

        return $groups;
    }

    public function listedTicketCount(): int
    {
        return array_sum(array_map('count', $this->ticketsByCategory));
    }

    /** @return list<SectionView> sections portant un texte propre à la liste des tickets */
    public function technicalNotes(): array
    {
        return array_values(array_filter(
            $this->sections,
            static fn (SectionView $s) => null !== ($s->content ?? $s->section->getRisks() ?? $s->section->getValidation()),
        ));
    }
}
