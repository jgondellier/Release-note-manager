<?php

declare(strict_types=1);

namespace App\Service\ReleaseNote;

use App\Entity\JiraTicket;
use App\Entity\ReleaseSection;
use App\Enum\ComponentGrouping;
use App\Enum\SectionCategory;
use App\Enum\SectionSourceType;
use App\Service\Jira\Dto\EpicReference;
use App\Service\Jira\Dto\JiraIssue;
use App\Service\ReleaseNote\Dto\IssueTypeRuleSet;
use App\Service\ReleaseNote\Dto\LabelRuleSet;
use App\Service\ReleaseNote\Dto\SectionPlan;

/**
 * Regroupement automatique initial des tickets, dans l'ordre :
 * - composant en catégorie principale (si le projet le demande) : une section par couple composant / étiquette,
 *   présentée sous le composant ;
 * - une section par Epic (titre initial = titre de l'Epic) ;
 * - une section par étiquette Jira (titre = phrase de la table de conversion, à défaut l'étiquette elle-même ;
 *   étiquettes « ignorées » exclues) ;
 * - une section par composant (si le projet l'utilise à défaut d'étiquette) ;
 * - sinon, regroupement selon les correspondances de types.
 * Un ticket portant plusieurs composants va dans le groupe de tous ses composants (« A + B »).
 *
 * Classe sans état ni dépendance : directement testable.
 */
final class SectionBuilder
{
    private const SEPARATOR = ' › ';
    /** Longueur de release_section.source_key. */
    private const KEY_MAX = 100;

    /**
     * @param list<JiraIssue>                   $issues
     * @param array<string, EpicReference|null> $epics
     *
     * @return list<SectionPlan> sections ordonnées : composants principaux, Epics (par titre), étiquettes puis composants
     *                           (ordre de la table puis titre), types (par position)
     */
    public function build(array $issues, array $epics, IssueTypeRuleSet $rules): array
    {
        /** @var array<string, SectionPlan> $plans */
        $plans = [];
        /** @var array<string, array<string, int>> $votes */
        $votes = [];
        foreach ($issues as $issue) {
            $plan = $this->planFor($issue, $epics[$issue->key] ?? null, $rules);
            $key = $plan->groupKey();
            $plans[$key] ??= $plan;
            $plans[$key]->issueKeys[] = $issue->key;
            if (!$issue->isEpic) {
                $category = $rules->match($issue->issueType)->category->value;
                $votes[$key][$category] = ($votes[$key][$category] ?? 0) + 1;
            }
        }

        foreach ($plans as $key => $plan) {
            // Catégorie majoritaire des tickets (Évolution pour un Epic seul), sauf si une règle ou le type la fixe.
            if (!$plan->categoryImposed && SectionSourceType::IssueType !== $plan->sourceType) {
                $count = $votes[$key] ?? [];
                arsort($count);
                $plan->category = [] === $count ? SectionCategory::Feature : SectionCategory::from((string) array_key_first($count));
            }
            // L'Epic lui-même en tête de sa section, puis les autres tickets par clé.
            $epicKey = SectionSourceType::Epic === $plan->sourceType ? $plan->sourceKey : null;
            usort($plan->issueKeys, static fn (string $a, string $b) => ($b === $epicKey) <=> ($a === $epicKey) ?: strnatcmp($a, $b));
        }

        $list = array_values($plans);
        usort($list, static fn (SectionPlan $a, SectionPlan $b) => self::rank($a) <=> self::rank($b)
            ?: $a->groupWeight <=> $b->groupWeight
            ?: strnatcasecmp((string) $a->groupTitle, (string) $b->groupTitle)
            // Tickets du composant sans étiquette : avant ses catégories secondaires.
            ?: ($b->title === $b->groupTitle) <=> ($a->title === $a->groupTitle)
            ?: $a->sortWeight <=> $b->sortWeight
            ?: strnatcasecmp($a->title, $b->title));

        return $list;
    }

    private static function rank(SectionPlan $plan): int
    {
        return null !== $plan->groupTitle ? 0 : match ($plan->sourceType) {
            SectionSourceType::Epic => 1,
            SectionSourceType::Label => 2,
            SectionSourceType::Component => 3,
            default => 4,
        };
    }

    /**
     * Section cible d'un ticket isolé (actualisation / ajout manuel).
     */
    public function planFor(JiraIssue $issue, ?EpicReference $epic, IssueTypeRuleSet $rules): SectionPlan
    {
        return $this->planForValues($issue->issueType, $issue->labels, $issue->components, $epic, $rules);
    }

    /**
     * Section où le regroupement automatique aurait placé un ticket déjà importé, d'après ses données
     * connues avant actualisation.
     */
    public function planForTicket(JiraTicket $ticket, IssueTypeRuleSet $rules): SectionPlan
    {
        $epicKey = $ticket->getEpicKey();
        $epic = null === $epicKey ? null : new EpicReference($epicKey, $ticket->getEpicName() ?? $epicKey);

        return $this->planForValues($ticket->getIssueType(), $ticket->getLabels(), $ticket->getComponents(), $epic, $rules);
    }

    /** Section créée d'après une étiquette ou un composant porté par le ticket (même si la table a changé depuis). */
    public function comesFromTicket(ReleaseSection $section, JiraTicket $ticket): bool
    {
        $key = (string) $section->getSourceKey();
        if (SectionSourceType::Label === $section->getSourceType()) {
            return \in_array($key, array_map(static fn (string $l) => self::key(LabelRuleSet::key($l)), $ticket->getLabels()), true);
        }

        return SectionSourceType::Component === $section->getSourceType()
            && [] === array_diff(explode(LabelRuleSet::JOIN, explode(self::SEPARATOR, $key)[0]), array_map(LabelRuleSet::key(...), $ticket->getComponents()));
    }

    /**
     * @param list<string> $labels
     * @param list<string> $components
     */
    private function planForValues(string $issueType, array $labels, array $components, ?EpicReference $epic, IssueTypeRuleSet $rules): SectionPlan
    {
        $rule = $rules->match($issueType);
        $component = ComponentGrouping::None === $rules->componentGrouping() ? null : $rules->components()->resolveAll($components);
        $label = $rules->labels()->resolve($labels);

        if (null !== $component && ComponentGrouping::Primary === $rules->componentGrouping()) {
            $category = $label['category'] ?? $component['category'];

            return new SectionPlan(
                SectionSourceType::Component,
                self::key($component['key'] . (null === $label ? '' : self::SEPARATOR . $label['key'])),
                $label['title'] ?? $component['title'],
                $category ?? $rule->category,
                $label['position'] ?? 0,
                $component['title'],
                $component['position'],
                null !== $category,
            );
        }
        if (null !== $epic) {
            return new SectionPlan(SectionSourceType::Epic, $epic->key, $epic->name, $rule->category, 0);
        }
        if (null !== $value = $label ?? $component) {
            return new SectionPlan(
                null !== $label ? SectionSourceType::Label : SectionSourceType::Component,
                self::key($value['key']),
                $value['title'],
                $value['category'] ?? $rule->category,
                $value['position'],
                categoryImposed: null !== $value['category'],
            );
        }

        return new SectionPlan(SectionSourceType::IssueType, $rule->sectionTitle, $rule->sectionTitle, $rule->category, $rule->position);
    }

    /** Clé limitée à la taille de la colonne, sans confondre deux valeurs longues. */
    private static function key(string $key): string
    {
        return mb_strlen($key) <= self::KEY_MAX ? $key : mb_substr($key, 0, self::KEY_MAX - 13) . '~' . substr(sha1($key), 0, 12);
    }
}
