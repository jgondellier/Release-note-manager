<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\ExternalConnection;
use App\Entity\JiraTicket;
use App\Entity\ReleaseSection;
use App\Enum\ComponentGrouping;
use App\Enum\ConnectionProvider;
use App\Enum\DeploymentType;
use App\Enum\SectionCategory;
use App\Enum\SectionSourceType;
use App\Service\Jira\AdfTextExtractor;
use App\Service\Jira\Dto\EpicReference;
use App\Service\Jira\JiraIssueNormalizer;
use App\Service\ReleaseNote\Dto\IssueTypeRule;
use App\Service\ReleaseNote\Dto\IssueTypeRuleSet;
use App\Service\ReleaseNote\Dto\LabelRuleSet;
use App\Service\ReleaseNote\SectionBuilder;
use App\Tests\Support\JiraFixtures;
use PHPUnit\Framework\TestCase;

final class SectionBuilderTest extends TestCase
{
    private function rules(): IssueTypeRuleSet
    {
        return (new IssueTypeRuleSet())
            ->add('Bug', new IssueTypeRule('Corrections', SectionCategory::Fix, 20))
            ->add('Bogue', new IssueTypeRule('Corrections', SectionCategory::Fix, 20))
            ->add('Story', new IssueTypeRule('Évolutions', SectionCategory::Feature, 10))
            ->add('Task', new IssueTypeRule('Tâches techniques', SectionCategory::Technical, 30))
            ->add('*', new IssueTypeRule('Autres', SectionCategory::Other, 90));
    }

    private function issues(array $raws): array
    {
        $connection = (new ExternalConnection())->setName('J')->setProvider(ConnectionProvider::Jira)->setDeploymentType(DeploymentType::Cloud)->setBaseUrl('https://j');
        $normalizer = new JiraIssueNormalizer(new AdfTextExtractor());

        return array_map(static fn ($r) => $normalizer->normalize($r, $connection), $raws);
    }

    public function testTicketsAreGroupedByEpicThenByType(): void
    {
        $issues = $this->issues([
            JiraFixtures::issue('CCS-3', 'Bug', 'Bug sans epic'),
            JiraFixtures::issue('CCS-4', 'bogue', 'Bogue en minuscules'),
            JiraFixtures::issue('CCS-5', 'Story', 'Story epic A'),
            JiraFixtures::issue('CCS-6', 'Bug', 'Bug epic A'),
            JiraFixtures::issue('CCS-7', 'Task', 'Tâche'),
            JiraFixtures::issue('CCS-8', 'Spike', 'Type inconnu'),
            JiraFixtures::issue('CCS-9', 'Story', 'Story epic B'),
        ]);
        $epics = [
            'CCS-5' => new EpicReference('CCS-1', 'Zeta : paiement'),
            'CCS-6' => new EpicReference('CCS-1', 'Zeta : paiement'),
            'CCS-9' => new EpicReference('CCS-2', 'Alpha : recherche'),
        ];

        $plans = (new SectionBuilder())->build($issues, $epics, $this->rules());
        $summary = array_map(static fn ($p) => [$p->sourceType, $p->title, $p->issueKeys], $plans);

        self::assertSame([
            [SectionSourceType::Epic, 'Alpha : recherche', ['CCS-9']],
            [SectionSourceType::Epic, 'Zeta : paiement', ['CCS-5', 'CCS-6']],
            [SectionSourceType::IssueType, 'Corrections', ['CCS-3', 'CCS-4']],
            [SectionSourceType::IssueType, 'Tâches techniques', ['CCS-7']],
            [SectionSourceType::IssueType, 'Autres', ['CCS-8']],
        ], $summary);
        self::assertSame('CCS-1', $plans[1]->sourceKey);
    }

    public function testEpicSectionCategoryFollowsMajorityOfTickets(): void
    {
        $issues = $this->issues([
            JiraFixtures::issue('CCS-5', 'Bug', 'b1'),
            JiraFixtures::issue('CCS-6', 'Bug', 'b2'),
            JiraFixtures::issue('CCS-7', 'Story', 's'),
        ]);
        $epic = new EpicReference('CCS-1', 'Epic');
        $plans = (new SectionBuilder())->build($issues, ['CCS-5' => $epic, 'CCS-6' => $epic, 'CCS-7' => $epic], $this->rules());

        self::assertCount(1, $plans);
        self::assertSame(SectionCategory::Fix, $plans[0]->category);
    }

    public function testFallbackSectionWhenNoRuleMatches(): void
    {
        $plans = (new SectionBuilder())->build($this->issues([JiraFixtures::issue('CCS-1', 'Spike', 's')]), [], new IssueTypeRuleSet());
        self::assertSame(IssueTypeRuleSet::FALLBACK_TITLE, $plans[0]->title);
    }

    public function testTicketsWithoutEpicAreGroupedByLabelBeforeType(): void
    {
        $issues = $this->issues([
            JiraFixtures::issue('CCS-2', 'Story', 'Epic gagne', ['labels' => ['gestion-client']]),
            JiraFixtures::issue('CCS-3', 'Bug', 'Bug client', ['labels' => ['release', 'gestion-client']]),
            JiraFixtures::issue('CCS-4', 'Story', 'Story client', ['labels' => ['gestion-client']]),
            JiraFixtures::issue('CCS-5', 'Task', 'Libellé brut', ['labels' => ['batch-nuit']]),
            JiraFixtures::issue('CCS-6', 'Bug', 'Seulement ignorée', ['labels' => ['release']]),
            JiraFixtures::issue('CCS-7', 'Bug', 'Sans étiquette'),
        ]);
        $rules = $this->rules()->withLabels((new LabelRuleSet())
            ->add('release', null, ignored: true)
            ->add('gestion-client', 'Évolutions de la gestion des clients', position: 10));

        $builder = new SectionBuilder();
        $plans = $builder->build($issues, ['CCS-2' => new EpicReference('CCS-1', 'Epic')], $rules);
        $summary = array_map(static fn ($p) => [$p->sourceType, $p->sourceKey, $p->title, $p->issueKeys], $plans);

        self::assertSame([
            [SectionSourceType::Epic, 'CCS-1', 'Epic', ['CCS-2']],
            [SectionSourceType::Label, 'gestion-client', 'Évolutions de la gestion des clients', ['CCS-3', 'CCS-4']],
            [SectionSourceType::Label, 'batch-nuit', 'batch-nuit', ['CCS-5']],
            [SectionSourceType::IssueType, 'Corrections', 'Corrections', ['CCS-6', 'CCS-7']],
        ], $summary);
        // Catégorie non imposée par la table : déduite des tickets (tâche → technique).
        self::assertSame(SectionCategory::Technical, $plans[2]->category);

        $plan = $builder->planFor($issues[2], null, $rules);
        self::assertSame([SectionSourceType::Label, 'gestion-client'], [$plan->sourceType, $plan->sourceKey]);
    }

    /** @return array{list<\App\Service\Jira\Dto\JiraIssue>, IssueTypeRuleSet} */
    private function componentCase(ComponentGrouping $grouping): array
    {
        $issue = static fn (string $key, string $type, array $components, array $labels) => JiraFixtures::issue($key, $type, $key, ['components' => array_map(static fn (string $c) => ['name' => $c], $components), 'labels' => $labels]);
        $issues = $this->issues([
            $issue('CCS-1', 'Story', ['front-web'], []),
            $issue('CCS-2', 'Bug', ['Front-Web'], ['paiement']),
            $issue('CCS-3', 'Story', ['batch', 'front-web'], ['paiement']),
            $issue('CCS-4', 'Task', ['batch', 'socle'], ['release']),
            $issue('CCS-5', 'Bug', [], ['paiement']),
            $issue('CCS-6', 'Bug', ['socle'], []),
        ]);
        $rules = $this->rules()
            ->withLabels((new LabelRuleSet())->add('paiement', 'Parcours de paiement')->add('release', null, ignored: true))
            ->withComponents($grouping, (new LabelRuleSet())->add('front-web', 'Espace client', position: 10)->add('socle', null, ignored: true));

        return [$issues, $rules];
    }

    public function testComponentIsUsedWhenThereIsNoLabel(): void
    {
        [$issues, $rules] = $this->componentCase(ComponentGrouping::Fallback);
        $plans = (new SectionBuilder())->build($issues, ['CCS-1' => new EpicReference('CCS-9', 'Epic')], $rules);

        self::assertSame([
            [SectionSourceType::Epic, 'Epic', null, ['CCS-1']],
            [SectionSourceType::Label, 'Parcours de paiement', null, ['CCS-2', 'CCS-3', 'CCS-5']],
            [SectionSourceType::Component, 'batch', null, ['CCS-4']],
            [SectionSourceType::IssueType, 'Corrections', null, ['CCS-6']],
        ], array_map(static fn ($p) => [$p->sourceType, $p->title, $p->groupTitle, $p->issueKeys], $plans));
    }

    public function testComponentAsMainCategoryAndLabelAsSecondary(): void
    {
        [$issues, $rules] = $this->componentCase(ComponentGrouping::Primary);
        $plans = (new SectionBuilder())->build($issues, ['CCS-1' => new EpicReference('CCS-9', 'Epic')], $rules);

        self::assertSame([
            ['front-web', 'Espace client', 'Espace client', ['CCS-1']],
            ['front-web › paiement', 'Parcours de paiement', 'Espace client', ['CCS-2']],
            ['front-web + batch › paiement', 'Parcours de paiement', 'Espace client + batch', ['CCS-3']],
            ['batch', 'batch', 'batch', ['CCS-4']],
            ['paiement', 'Parcours de paiement', null, ['CCS-5']],
            ['Corrections', 'Corrections', null, ['CCS-6']],
        ], array_map(static fn ($p) => [$p->sourceKey, $p->title, $p->groupTitle, $p->issueKeys], $plans));
        self::assertSame('Espace client › Parcours de paiement', $plans[1]->fullTitle());
        self::assertSame(SectionCategory::Technical, $plans[3]->category);
    }

    public function testTicketsWithTheSameComponentsAreGroupedWhateverTheirOrder(): void
    {
        $issue = static fn (string $key, array $components) => JiraFixtures::issue($key, 'Story', $key, ['components' => array_map(static fn (string $c) => ['name' => $c], $components), 'labels' => []]);
        $issues = $this->issues([$issue('CCS-1', ['Batch', 'Front']), $issue('CCS-2', ['front', 'batch', 'socle']), $issue('CCS-3', ['Front']), $issue('CCS-4', ['Batch', 'Front', 'API'])]);
        // « socle » est ignoré ; « api » et « batch » ont le même titre, qui n'est pas répété.
        $table = (new LabelRuleSet())->add('front', 'Espace client', position: 10)->add('batch', 'Traitements', position: 20)->add('api', 'Traitements', position: 30)->add('socle', null, ignored: true);

        foreach ([ComponentGrouping::Primary, ComponentGrouping::Fallback] as $grouping) {
            $plans = (new SectionBuilder())->build($issues, [], $this->rules()->withComponents($grouping, $table));
            self::assertSame([
                ['front', 'Espace client', ['CCS-3']],
                ['front + batch', 'Espace client + Traitements', ['CCS-1', 'CCS-2']],
                ['front + batch + api', 'Espace client + Traitements', ['CCS-4']],
            ], array_map(static fn ($p) => [$p->sourceKey, $p->title, $p->issueKeys], $plans));
        }
    }

    public function testSectionComesFromTheTicketOnlyIfItHasAllItsComponents(): void
    {
        $section = (new ReleaseSection())->setSourceType(SectionSourceType::Component)->setSourceKey('front + batch › paiement');
        $builder = new SectionBuilder();
        self::assertTrue($builder->comesFromTicket($section, (new JiraTicket())->setComponents(['Batch', 'Front', 'API'])));
        self::assertFalse($builder->comesFromTicket($section, (new JiraTicket())->setComponents(['Front'])));
    }

    public function testComponentIsIgnoredByDefaultAndLongKeysFitTheColumn(): void
    {
        [$issues, $rules] = $this->componentCase(ComponentGrouping::None);
        foreach ((new SectionBuilder())->build($issues, [], $rules) as $plan) {
            self::assertNotSame(SectionSourceType::Component, $plan->sourceType);
        }

        $rules->withComponents(ComponentGrouping::Primary, new LabelRuleSet());
        $keys = [];
        foreach (['a', 'b'] as $end) {
            $issue = JiraFixtures::issue('CCS-1', 'Bug', 's', ['components' => [['name' => str_repeat('é', 120) . $end]], 'labels' => []]);
            $keys[] = (new SectionBuilder())->planFor($this->issues([$issue])[0], null, $rules)->sourceKey;
        }
        self::assertSame(100, mb_strlen($keys[0]));
        self::assertNotSame($keys[0], $keys[1]);
    }
}
