<?php

declare(strict_types=1);

namespace App\Service\TicketList\Dto;

use App\Entity\JiraTicket;
use App\Service\Jira\Dto\JiraIssue;

/**
 * Effet d'une liste de tickets sur une release existante.
 */
final class UpdatePlan
{
    /**
     * @param list<JiraIssue>                                         $added
     * @param list<array{ticket: JiraTicket, changes: list<string>}>  $updated
     * @param list<JiraTicket>                                        $absent tickets de la release absents de la liste (conservés)
     */
    public function __construct(
        public readonly array $added,
        public readonly array $updated,
        public readonly int $unchanged,
        public readonly array $absent,
    ) {
    }
}
