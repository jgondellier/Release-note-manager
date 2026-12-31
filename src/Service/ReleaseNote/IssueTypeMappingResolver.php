<?php

declare(strict_types=1);

namespace App\Service\ReleaseNote;

use App\Entity\LabelMapping;
use App\Entity\Project;
use App\Enum\ComponentGrouping;
use App\Enum\MappingSource;
use App\Repository\IssueTypeMappingRepository;
use App\Repository\LabelMappingRepository;
use App\Service\ReleaseNote\Dto\IssueTypeRuleSet;
use App\Service\ReleaseNote\Dto\LabelRuleSet;

class IssueTypeMappingResolver
{
    public function __construct(
        private readonly IssueTypeMappingRepository $repository,
        private readonly LabelMappingRepository $labelRepository,
    ) {
    }

    /** Règles de types de tickets du projet, avec la table de conversion des étiquettes et des composants. */
    public function forProject(?Project $project): IssueTypeRuleSet
    {
        $mappings = $this->labelRepository->findApplicableTo($project);
        $of = static fn (MappingSource $source) => LabelRuleSet::fromMappings(array_values(array_filter($mappings, static fn (LabelMapping $m) => $source === $m->getSource())));

        return IssueTypeRuleSet::fromMappings($this->repository->findApplicableTo($project))
            ->withLabels($of(MappingSource::Label))
            ->withComponents($project?->getComponentGrouping() ?? ComponentGrouping::None, $of(MappingSource::Component));
    }
}
