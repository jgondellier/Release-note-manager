<?php

declare(strict_types=1);

namespace App\Service\TicketList;

use App\Entity\JiraTicket;
use App\Entity\Project;
use App\Entity\Release;
use App\Enum\ReleaseStatus;
use App\Repository\ReleaseRepository;
use App\Service\Jira\Dto\EpicReference;
use App\Service\Jira\Dto\JiraIssue;
use App\Service\Jira\Dto\JiraVersion;
use App\Service\ReleaseNote\Dto\ImportPreview;
use App\Service\ReleaseNote\IssueTypeMappingResolver;
use App\Service\ReleaseNote\JiraTicketMapper;
use App\Service\ReleaseNote\ReleaseAlreadyExistsException;
use App\Service\ReleaseNote\ReleaseImportService;
use App\Service\ReleaseNote\SectionBuilder;
use App\Service\TicketList\Dto\TicketList;
use App\Service\TicketList\Dto\UpdatePlan;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Création et mise à jour d'une release à partir d'une liste de tickets (CSV ou texte), sans appel à Jira.
 * Le regroupement en sections est celui de l'import Jira.
 */
class TicketListImportService
{
    public function __construct(
        private readonly TicketListParser $parser,
        private readonly IssueTypeMappingResolver $mappingResolver,
        private readonly SectionBuilder $sectionBuilder,
        private readonly JiraTicketMapper $ticketMapper,
        private readonly ReleaseImportService $importService,
        private readonly ReleaseRepository $releases,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function read(Project $project, string $content, bool $allDone): TicketList
    {
        return $this->parser->parse($content, $project->getJiraProjectKey(), $project->getJiraConnection()?->getBaseUrl() ?? '', $allDone);
    }

    public function findExisting(Project $project, string $versionName): ?Release
    {
        return $this->releases->findOneByProjectAndVersion($project, Release::listVersionId($versionName))
            ?? $this->releases->findOneBy(['project' => $project, 'jiraVersionName' => trim($versionName)]);
    }

    public function preview(Project $project, string $versionName, ?\DateTimeImmutable $releaseDate, TicketList $list): ImportPreview
    {
        $version = new JiraVersion(Release::listVersionId($versionName), trim($versionName), null, false, false, $releaseDate, null);

        return new ImportPreview($version, $list->issues, $list->epics, $this->sectionBuilder->build($list->issues, $list->epics, $this->mappingResolver->forProject($project)));
    }

    /** @throws ReleaseAlreadyExistsException */
    public function import(Project $project, ImportPreview $preview, string $title): Release
    {
        $version = $preview->version;
        if (null !== $existing = $this->findExisting($project, $version->name)) {
            throw new ReleaseAlreadyExistsException($existing);
        }
        $release = (new Release())
            ->setProject($project)
            ->setJiraVersionId($version->id)
            ->setJiraVersionName($version->name)
            ->setReleaseDate($version->releaseDate)
            ->setStatus(ReleaseStatus::Draft)
            ->setTitle('' !== trim($title) ? $title : sprintf('%s — version %s', $project->getName(), $version->name));
        $this->importService->populate($release, $preview);
        $release->recordSync(self::report(\count($preview->issues), 0, 0, \count($preview->plans)));
        $this->em->persist($release);
        $this->em->flush();

        return $release;
    }

    /** Effet de la liste sur la release, sans rien modifier. */
    public function planUpdate(Release $release, TicketList $list): UpdatePlan
    {
        $added = $updated = $seen = [];
        $unchanged = 0;
        foreach ($list->issues as $issue) {
            $ticket = $release->findTicketByKey($issue->key);
            if (null === $ticket) {
                $added[] = $issue;
                continue;
            }
            $seen[$ticket->getJiraKey()] = true;
            // Calcul sur une copie : le ticket n'est pas modifié.
            $changes = $this->ticketMapper->apply(clone $ticket, ...$this->merge($ticket, $issue, $list));
            if ([] === $changes) {
                ++$unchanged;
            } else {
                $updated[] = ['ticket' => $ticket, 'changes' => $changes];
            }
        }
        $absent = array_values(array_filter($release->getTickets()->toArray(), static fn (JiraTicket $t) => !$t->isExcluded() && !isset($seen[$t->getJiraKey()])));

        return new UpdatePlan($added, $updated, $unchanged, $absent);
    }

    /**
     * Ajoute les nouveaux tickets (section correspondante, créée au besoin) et met à jour les données des tickets
     * connus. Aucun texte, classement ou retrait n'est modifié ; les tickets absents de la liste restent en place.
     */
    public function applyUpdate(Release $release, TicketList $list): UpdatePlan
    {
        if ($release->isArchived()) {
            throw new \LogicException('Cette release est archivée : désarchivez-la pour la modifier.');
        }
        $project = $release->getProject();
        \assert(null !== $project);
        $plan = $this->planUpdate($release, $list);
        foreach ($list->issues as $issue) {
            if (null !== $ticket = $release->findTicketByKey($issue->key)) {
                $this->ticketMapper->apply($ticket, ...$this->merge($ticket, $issue, $list));
            }
        }

        $created = 0;
        $rules = $this->mappingResolver->forProject($project);
        $remaining = [];
        foreach ($plan->added as $issue) {
            $epic = $list->epics[$issue->key] ?? null;
            $target = $this->sectionBuilder->planFor($issue, $epic, $rules);
            foreach ($release->getSections() as $section) {
                if ($section->getSourceType() === $target->sourceType && null !== $section->getSourceKey() && 0 === strcasecmp($section->getSourceKey(), $target->sourceKey)) {
                    $ticket = new JiraTicket();
                    $this->ticketMapper->apply($ticket, $issue, $epic);
                    $ticket->setPosition($section->getNextTicketPosition());
                    $release->addTicket($ticket);
                    $section->addTicket($ticket);
                    continue 2;
                }
            }
            $remaining[] = $issue;
        }
        if ([] !== $remaining) {
            $preview = $this->preview($project, $release->getJiraVersionName(), null, new TicketList($remaining, $list->epics, [], []));
            $this->importService->populate($release, $preview);
            $created = \count($preview->plans);
        }
        $release->recordSync(self::report(\count($plan->added), \count($plan->updated), $plan->unchanged, $created));
        $release->touch();
        $this->em->flush();

        return $plan;
    }

    /**
     * Complète un ticket de la liste avec les valeurs déjà connues pour les champs que la liste ne contient pas
     * (une liste « clé + résumé » n'efface ni le statut ni l'Epic).
     *
     * @return array{JiraIssue, ?EpicReference}
     */
    private function merge(JiraTicket $ticket, JiraIssue $issue, TicketList $list): array
    {
        $has = static fn (string $field) => $list->provides($issue->key, $field);
        $status = $has('status') ? $issue->status : $ticket->getStatus();
        $statusCategory = $issue->statusCategory;
        // Catégorie déduite du libellé : celle donnée auparavant par Jira pour ce même statut est plus sûre.
        if ('done' !== $statusCategory && !$has('statusCategory') && $status === $ticket->getStatus()) {
            $statusCategory = $ticket->getStatusCategory();
        }
        $epic = $list->epics[$issue->key] ?? null;
        // Un ticket Epic porte sa propre clé : une colonne « Epic Link » vide ne la lui retire pas.
        if (!$issue->isEpic && (!$has('epic') || ($ticket->getEpicKey() === $ticket->getJiraKey() && !$has('type')))) {
            $epic = null === $ticket->getEpicKey() ? null : new EpicReference($ticket->getEpicKey(), $ticket->getEpicName() ?? $ticket->getEpicKey());
        } elseif (null !== $epic && $epic->key === $epic->name && $epic->key === $ticket->getEpicKey()) {
            $epic = new EpicReference($epic->key, $ticket->getEpicName() ?? $epic->name);
        }
        $names = static fn (array $versions) => array_column($versions, 'name');

        return [new JiraIssue(
            id: $ticket->getJiraIssueId(),
            key: $ticket->getJiraKey(),
            issueType: $has('type') ? $issue->issueType : $ticket->getIssueType(),
            isEpic: $issue->isEpic,
            isSubtask: false,
            summary: $has('summary') ? $issue->summary : $ticket->getSummary(),
            description: $has('description') ? $issue->description : $ticket->getDescription(),
            status: $status,
            statusCategory: $statusCategory,
            priority: $has('priority') ? $issue->priority : $ticket->getPriority(),
            components: $has('components') && !self::sameValues($issue->components, $ticket->getComponents()) ? $issue->components : $ticket->getComponents(),
            labels: $has('labels') && !self::sameValues($issue->labels, $ticket->getLabels()) ? $issue->labels : $ticket->getLabels(),
            fixVersions: $has('versions') && !self::sameValues($names($issue->fixVersions), $names($ticket->getFixVersions())) ? $issue->fixVersions : $ticket->getFixVersions(),
            parentKey: $has('epic') ? $issue->parentKey : $ticket->getParentKey(),
            parentIsEpic: $issue->parentIsEpic,
            parentSummary: null,
            epicLinkKey: $issue->epicLinkKey,
            url: '' !== $issue->url ? $issue->url : $ticket->getJiraUrl(),
            updatedAt: $ticket->getJiraUpdatedAt(),
            diagnostic: $has('resolution') || null === $ticket->getRawData() ? $issue->diagnostic : $ticket->getRawData(),
        ), $epic];
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     */
    private static function sameValues(array $a, array $b): bool
    {
        return [] === array_diff($a, $b) && [] === array_diff($b, $a);
    }

    /** @return array<string, int|string> */
    private static function report(int $added, int $updated, int $unchanged, int $sections): array
    {
        return ['type' => 'list', 'added' => $added, 'updated' => $updated, 'unchanged' => $unchanged, 'removed' => 0, 'inaccessible' => 0, 'sections_created' => $sections];
    }
}
