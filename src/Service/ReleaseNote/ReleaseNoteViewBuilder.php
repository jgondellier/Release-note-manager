<?php

declare(strict_types=1);

namespace App\Service\ReleaseNote;

use App\Entity\JiraTicket;
use App\Entity\Release;
use App\Entity\ReleaseSection;
use App\Enum\PublicationFormat;
use App\Enum\SectionCategory;
use App\Enum\TicketSyncState;
use App\Service\ReleaseNote\Dto\LabelRuleSet;
use App\Service\ReleaseNote\Dto\ReleaseNoteView;
use App\Service\ReleaseNote\Dto\SectionView;

/**
 * Construit le modèle de vue d'un format à partir de la release source.
 *
 * Aucun contenu n'est inventé : un champ vide n'est pas affiché. Les seuls
 * replis utilisés sont des textes saisis par l'utilisateur dans un autre champ
 * (ex. descriptif commun si le wording fonctionnel est vide) ; ils sont signalés
 * dans les avertissements de l'éditeur.
 */
final class ReleaseNoteViewBuilder
{
    public function __construct(
        private readonly LinkListParser $linkParser,
        private readonly IssueTypeMappingResolver $mappingResolver,
    ) {
    }

    public function build(Release $release, PublicationFormat $format): ReleaseNoteView
    {
        $project = $release->getProject();
        \assert(null !== $project);

        $sections = $release->getSections()->toArray();
        usort($sections, static fn (ReleaseSection $a, ReleaseSection $b) => [$a->getPosition(), $a->getId()] <=> [$b->getPosition(), $b->getId()]);

        $views = [];
        $actions = [];
        $warnings = [];
        $categoryStats = [];
        $ticketsByCategory = [];
        $ticketsByGroup = [];
        $rules = $this->mappingResolver->forProject($project);

        foreach ($sections as $section) {
            if (!$section->isVisibleIn($format)) {
                continue;
            }
            $tickets = $section->getActiveTickets();
            usort($tickets, static fn (JiraTicket $a, JiraTicket $b) => [$a->getPosition(), $a->getId()] <=> [$b->getPosition(), $b->getId()]);

            [$content, $usedFallback] = $this->contentFor($section, $format);
            $title = $section->getTitleFor($format);
            $group = $section->getGroupTitle();
            $shortTitle = $title;
            // Hors de son groupe (actions, avertissements, compléments), la section rappelle sa catégorie principale.
            $title = null === $group || $group === $title ? $title : $group . ' — ' . $title;
            if ($usedFallback) {
                $warnings[] = sprintf('« %s » : pas de texte spécifique au format %s, le descriptif commun est utilisé.', $title, $format->label());
            }
            if (null === $content && PublicationFormat::It !== $format) {
                $warnings[] = sprintf('« %s » : aucun texte rédigé pour le format %s, seuls les résumés des tickets sont affichés.', $title, $format->label());
            }
            foreach ($tickets as $ticket) {
                if (TicketSyncState::Active !== $ticket->getSyncState()) {
                    $warnings[] = sprintf('%s (%s) : %s.', $ticket->getJiraKey(), $title, mb_strtolower($ticket->getSyncState()->label()));
                }
            }

            $views[] = new SectionView(
                section: $section,
                title: $shortTitle,
                fullTitle: $title,
                category: $section->getCategory(),
                content: $content,
                delivered: $section->isDelivered(),
                tickets: $tickets,
                links: $this->linkParser->parse($section->getLinks()),
            );

            if (PublicationFormat::Functional === $format && [] !== $tickets && !$section->isDelivered()) {
                $warnings[] = sprintf('« %s » : livraison non confirmée (tickets non terminés).', $title);
            }

            if (null !== $section->getActionRequired()) {
                $actions[] = ['title' => $title, 'text' => $section->getActionRequired()];
            }
            foreach ($tickets as $ticket) {
                $isSectionEpic = $section->isTitledByEpic($ticket);
                // Chaque ticket selon son propre type ; à défaut de correspondance, la catégorie de sa section.
                $category = $rules->match($ticket->getIssueType())->category;
                if (SectionCategory::Other === $category) {
                    $category = $section->getCategory();
                }
                // Le ticket Epic n'est pas une évolution de plus : son titre est déjà celui de la section.
                if (!$isSectionEpic) {
                    $categoryStats[$category->value] = ($categoryStats[$category->value] ?? 0) + 1;
                }
                if (!$isSectionEpic || 1 === \count($tickets)) {
                    if (null === $group) {
                        $ticketsByCategory[$category->value][] = ['ticket' => $ticket, 'subject' => $shortTitle];
                    } else {
                        $ticketsByGroup[$group][] = ['ticket' => $ticket, 'subject' => $group === $shortTitle ? '' : $shortTitle];
                    }
                }
            }
        }

        $unassigned = \count($release->getUnassignedTickets());
        if ($unassigned > 0) {
            $warnings[] = sprintf('%d ticket(s) non classé(s) : ils n\'apparaissent dans aucun format.', $unassigned);
        }
        if ([] === $views) {
            $warnings[] = 'Aucune section visible dans ce format.';
        }
        [$componentGroups, $allTickets] = $this->byComponent([...array_values($ticketsByGroup), ...array_values($ticketsByCategory)], $rules->components());

        return new ReleaseNoteView(
            format: $format,
            release: $release,
            project: $project,
            title: $release->getTitle(),
            intro: $this->introFor($release, $format),
            sections: $views,
            links: $this->linkParser->parse($release->getUsefulLinks()),
            actions: $actions,
            categoryStats: $categoryStats,
            ticketsByCategory: $ticketsByCategory,
            ticketsByGroup: $ticketsByGroup,
            jiraVersionUrl: $this->jiraVersionUrl($release),
            warnings: array_values(array_unique($warnings)),
            componentGroups: $componentGroups,
            allTickets: $allTickets,
        );
    }

    /**
     * Mêmes tickets que la liste, filtrés par composant : composants traduits d'abord (selon leur priorité), puis les
     * autres par nom, et les tickets sans composant à la fin.
     *
     * @param list<list<array{ticket: JiraTicket, subject: string}>> $lists
     *
     * @return array{0: list<array{title: ?string, rows: list<array{ticket: JiraTicket, subject: string}>}>, 1: list<array{ticket: JiraTicket, subject: string, components: list<string>}>}
     */
    private function byComponent(array $lists, LabelRuleSet $table): array
    {
        $all = array_merge(...$lists);
        usort($all, static fn (array $a, array $b) => strnatcasecmp($a['ticket']->getJiraKey(), $b['ticket']->getJiraKey()));

        $positions = $groups = $without = [];
        foreach ($all as $i => $row) {
            $components = $table->candidates($row['ticket']->getComponents());
            // Deux composants traduits par le même titre ne font qu'un filtre.
            $all[$i]['components'] = array_values(array_unique(array_column($components, 'title')));
            foreach ($components as $component) {
                $title = $component['title'];
                $positions[$title] = min($positions[$title] ?? PHP_INT_MAX, $component['position']);
            }
            foreach ($all[$i]['components'] as $title) {
                $groups[$title][] = $row;
            }
            if ([] === $components) {
                $without[] = $row;
            }
        }
        uksort($groups, static fn (string|int $a, string|int $b) => $positions[$a] <=> $positions[$b] ?: strnatcasecmp((string) $a, (string) $b));

        $result = [];
        foreach ($groups as $title => $rows) {
            $result[] = ['title' => (string) $title, 'rows' => $rows];
        }
        if ([] !== $without && [] !== $result) {
            $result[] = ['title' => null, 'rows' => $without];
        }

        return [$result, $all];
    }

    /** @return array{0: ?string, 1: bool} [contenu, repli utilisé] */
    private function contentFor(ReleaseSection $section, PublicationFormat $format): array
    {
        $specific = match ($format) {
            PublicationFormat::It => $section->getItContent(),
            // Les textes saisis pour l'ancien format Communication servent tant que le texte fonctionnel est vide.
            PublicationFormat::Functional, PublicationFormat::Communication => $section->getFunctionalContent() ?? $section->getCommunicationContent(),
            PublicationFormat::AcceptanceReport => null,
        };
        if (PublicationFormat::It === $format) {
            // Liste des tickets : le contenu technique est facultatif, sans repli.
            return [$specific, false];
        }
        if (null !== $specific) {
            return [$specific, false];
        }

        return [$section->getDescription(), null !== $section->getDescription()];
    }

    private function introFor(Release $release, PublicationFormat $format): ?string
    {
        return match ($format) {
            PublicationFormat::It => $release->getItIntro(),
            PublicationFormat::Functional, PublicationFormat::Communication => $release->getFunctionalIntro() ?? $release->getCommunicationIntro(),
            PublicationFormat::AcceptanceReport => null,
        };
    }

    private function jiraVersionUrl(Release $release): ?string
    {
        $project = $release->getProject();
        $connection = $project?->getJiraConnection();
        if (null === $connection || '' === $release->getJiraVersionId() || $release->isFromList()) {
            return null;
        }

        return sprintf('%s/projects/%s/versions/%s', $connection->getBaseUrl(), rawurlencode($project->getJiraProjectKey()), rawurlencode($release->getJiraVersionId()));
    }

    /** Ordre d'affichage des catégories. */
    public static function categoryOrder(): array
    {
        return [SectionCategory::Feature, SectionCategory::Fix, SectionCategory::Technical, SectionCategory::Other];
    }
}
