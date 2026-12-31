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
     * @param array<string, list<array{ticket: JiraTicket, subject: string}>> $ticketsByGroup    idem pour les sections ayant une catégorie principale, par titre de celle-ci
     * @param list<array{title: ?string, rows: list<array{ticket: JiraTicket, subject: string}>}> $componentGroups tickets filtrés par composant (un ticket est repris sous chacun des siens) ; title null : sans composant
     * @param list<array{ticket: JiraTicket, subject: string, components: list<string>}>         $allTickets      tous les tickets de la liste, par clé, avec les titres de leurs composants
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
        public readonly array $ticketsByGroup,
        public readonly ?string $jiraVersionUrl,
        public readonly array $warnings,
        public readonly array $componentGroups = [],
        public readonly array $allTickets = [],
    ) {
    }

    /**
     * Sections par catégorie principale (composant), puis par catégorie pour les autres.
     *
     * @return list<array{title: ?string, category: ?string, sections: list<SectionView>}> title null : titre de la catégorie
     */
    public function sectionGroups(): array
    {
        $named = $byCategory = [];
        foreach ($this->sections as $view) {
            $group = $view->section->getGroupTitle();
            if (null === $group) {
                $byCategory[$view->category->value][] = $view;
            } else {
                $named[$group][] = $view;
            }
        }
        // Une section sans sous-titre passe en tête : elle semblerait sinon appartenir à la précédente.
        foreach ($named as $group => &$views) {
            usort($views, static fn (SectionView $a, SectionView $b) => ($b->title === (string) $group) <=> ($a->title === (string) $group));
        }
        unset($views);

        return self::groups($named, $byCategory, 'sections');
    }

    /** @return list<array{title: ?string, category: ?string, rows: list<array{ticket: JiraTicket, subject: string}>}> */
    public function ticketGroups(): array
    {
        return self::groups($this->ticketsByGroup, $this->ticketsByCategory, 'rows');
    }

    /**
     * @param array<string, list<mixed>> $named
     * @param array<string, list<mixed>> $byCategory
     */
    private static function groups(array $named, array $byCategory, string $field): array
    {
        $groups = [];
        foreach ($named as $title => $items) {
            $groups[] = ['title' => (string) $title, 'category' => null, $field => $items];
        }
        foreach (['feature', 'fix', 'other', 'technical'] as $category) {
            if (isset($byCategory[$category])) {
                $groups[] = ['title' => null, 'category' => $category, $field => $byCategory[$category]];
            }
        }

        return $groups;
    }

    public function listedTicketCount(): int
    {
        return array_sum(array_map('count', [...array_values($this->ticketsByCategory), ...array_values($this->ticketsByGroup)]));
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
