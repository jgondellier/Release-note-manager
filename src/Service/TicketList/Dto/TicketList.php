<?php

declare(strict_types=1);

namespace App\Service\TicketList\Dto;

use App\Service\Jira\Dto\EpicReference;
use App\Service\Jira\Dto\JiraIssue;

/**
 * Tickets lus dans un export CSV ou une liste collée.
 */
final class TicketList
{
    /**
     * @param list<JiraIssue>                   $issues   sans doublon ni sous-tâche
     * @param array<string, EpicReference|null> $epics    Epic de chaque ticket, par clé de ticket
     * @param array<string, list<string>>       $provided champs réellement présents dans la liste, par clé de ticket
     * @param list<string>                      $warnings
     */
    public function __construct(
        public readonly array $issues,
        public readonly array $epics,
        public readonly array $provided,
        public readonly array $warnings,
    ) {
    }

    public function provides(string $key, string $field): bool
    {
        return \in_array($field, $this->provided[$key] ?? [], true);
    }
}
