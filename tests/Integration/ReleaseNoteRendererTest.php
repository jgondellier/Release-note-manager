<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\PublicationFormat;
use App\Service\ReleaseNote\ReleaseImportService;
use App\Service\ReleaseNote\ReleaseNoteRenderer;
use App\Tests\Support\DatabaseTestCase;
use App\Tests\Support\JiraFixtures;

final class ReleaseNoteRendererTest extends DatabaseTestCase
{
    public function testBothFormatsAreRenderedWithTheirOwnWording(): void
    {
        $project = $this->createProject();
        $issues = [
            JiraFixtures::issue('CCS-1', 'Epic', 'Recherche', [], '10042', true),
            JiraFixtures::issue('CCS-2', 'Story', 'Filtrer <les> dossiers', ['parent' => JiraFixtures::parent('CCS-1', 'Recherche')]),
            JiraFixtures::issue('CCS-4', 'Bug', 'Date erronée', ['status' => ['name' => 'En cours', 'statusCategory' => ['key' => 'indeterminate']]]),
        ];
        $this->fakeJiraCloud($issues);
        $release = $this->service(ReleaseImportService::class)->import($project, '10042');
        $release->setItIntro('Intro IT')->setFunctionalIntro('Intro fonctionnelle');
        [$epic, $fixes] = $release->getSections()->toArray();
        $epic->setItContent('Index **SQL** ajouté')->setRisks('Charge base')->setFunctionalContent('Parcours simplifié')
            ->setImpact('Écran réorganisé')->setActionRequired('Former les équipes');
        $fixes->setFunctionalContent('Correction de dates');
        $this->em->flush();

        /** @var ReleaseNoteRenderer $renderer */
        $renderer = $this->service(ReleaseNoteRenderer::class);

        $it = $renderer->renderWeb($release, PublicationFormat::It);
        self::assertStringContainsString('CCS-2', $it, 'Le format IT expose les clés Jira');
        self::assertStringContainsString('Filtrer &lt;les&gt; dossiers', $it, 'Échappement des données Jira');
        self::assertStringContainsString('<strong>SQL</strong>', $it);
        self::assertStringContainsString('Risques et points de vigilance', $it);
        self::assertStringNotContainsString('Tests et validations', $it, 'Aucune validation inventée');

        $functional = $renderer->renderWeb($release, PublicationFormat::Functional);
        self::assertStringContainsString('Parcours simplifié', $functional);
        self::assertStringNotContainsString('CCS-2', $functional, 'Le format fonctionnel masque les clés Jira');
        self::assertStringContainsString('Former les équipes', $functional);

        foreach (PublicationFormat::releaseNoteFormats() as $format) {
            $storage = $renderer->renderStorage($release, $format);
            $renderer->assertWellFormed($storage);
            self::assertStringNotContainsString('<script', $storage);
            self::assertStringNotContainsString('class="', $storage, 'Pas de CSS navigateur dans le format Confluence');
            self::assertStringNotContainsString('&lt;p&gt;', $storage, 'Contenu des encadrés non ré-échappé');
        }
        self::assertStringContainsString('ac:name="status"', $renderer->renderStorage($release, PublicationFormat::It));
        self::assertSame('CCS 2.4.0 — Liste des tickets', $renderer->pageTitle($release, PublicationFormat::It));
    }

    public function testFunctionalSummaryCountsTicketsByTheirOwnTypeNotSections(): void
    {
        $project = $this->createProject();
        $epic = JiraFixtures::parent('CCS-1', 'Recherche');
        $issues = [
            JiraFixtures::issue('CCS-1', 'Epic', 'Recherche', [], '10042', true),
            JiraFixtures::issue('CCS-2', 'Story', 'Filtrer', ['parent' => $epic]),
            JiraFixtures::issue('CCS-3', 'Story', 'Exporter', ['parent' => $epic]),
            JiraFixtures::issue('CCS-4', 'Bug', 'Bug de la recherche', ['parent' => $epic]),
            JiraFixtures::issue('CCS-5', 'Bug', 'Date erronée'),
            JiraFixtures::issue('CCS-6', 'Bug', 'Libellé faux'),
        ];
        $this->fakeJiraCloud($issues);
        $release = $this->service(ReleaseImportService::class)->import($project, '10042');
        // 2 sections (1 Epic « évolution » + 1 « Corrections ») mais 2 stories et 3 bugs.
        self::assertCount(2, $release->getSections());

        $renderer = $this->service(ReleaseNoteRenderer::class);
        $web = $renderer->renderWeb($release, PublicationFormat::Functional);
        self::assertStringContainsString('<strong>2</strong> évolutions fonctionnelles', $web);
        self::assertStringContainsString('<strong>3</strong> corrections', $web, 'Le bug rattaché à l\'Epic compte comme correction');
        $storage = $renderer->renderStorage($release, PublicationFormat::Functional);
        self::assertStringContainsString('<ac:parameter ac:name="title">2 évolutions fonctionnelles</ac:parameter>', $storage);
        self::assertStringContainsString('<ac:parameter ac:name="title">3 corrections</ac:parameter>', $storage);
    }

    public function testTicketListIsGroupedByTheCategoryOfEachTicket(): void
    {
        $project = $this->createProject();
        $epic = JiraFixtures::parent('CCS-1', 'Recherche');
        $issues = [
            JiraFixtures::issue('CCS-1', 'Epic', 'Recherche', [], '10042', true),
            JiraFixtures::issue('CCS-2', 'Story', 'Filtrer', ['parent' => $epic]),
            JiraFixtures::issue('CCS-4', 'Bug', 'Bug de la recherche', ['parent' => $epic]),
            JiraFixtures::issue('CCS-5', 'Bug', 'Date erronée'),
            JiraFixtures::issue('CCS-9', 'Epic', 'Epic sans ticket', [], '10042', true),
        ];
        $this->fakeJiraCloud($issues);
        $release = $this->service(ReleaseImportService::class)->import($project, '10042');
        $release->getSections()->first()->setDescription('Descriptif réservé au fonctionnel')->setValidation('Recette faite');

        $renderer = $this->service(ReleaseNoteRenderer::class);
        $view = $renderer->buildView($release, PublicationFormat::It);
        $keys = array_map(static fn (array $rows) => array_map(static fn (array $r) => $r['ticket']->getJiraKey(), $rows), $view->ticketsByCategory);
        self::assertSame(['CCS-4', 'CCS-5'], $keys['fix'], 'Le bug de l\'Epic est listé avec les corrections');
        self::assertContains('CCS-2', $keys['feature']);
        self::assertNotContains('CCS-1', array_merge(...array_values($keys)), 'L\'Epic est déjà le sujet de ses tickets');
        self::assertContains('CCS-9', array_merge(...array_values($keys)), 'Un Epic seul reste listé');
        self::assertSame(4, $view->listedTicketCount());

        foreach ([$renderer->renderWeb($release, PublicationFormat::It), $renderer->renderStorage($release, PublicationFormat::It), $renderer->renderEmail($release, PublicationFormat::It)] as $html) {
            self::assertStringContainsString('Corrections (2)', $html);
            self::assertStringContainsString('Recette faite', $html);
            self::assertStringNotContainsString('Descriptif réservé', $html);
        }
    }

    public function testFormerCommunicationTextsAreUsedUntilFunctionalOnesAreWritten(): void
    {
        $project = $this->createProject();
        $issues = [JiraFixtures::issue('CCS-2', 'Story', 'Filtrer')];
        $this->fakeJiraCloud($issues);
        $release = $this->service(ReleaseImportService::class)->import($project, '10042');
        $section = $release->getSections()->first();
        $release->setCommunicationIntro('Ancienne intro');
        $section->setCommunicationContent('Ancien texte')->setDescription('Descriptif');

        $renderer = $this->service(ReleaseNoteRenderer::class);
        $view = $renderer->buildView($release, PublicationFormat::Functional);
        self::assertSame(['Ancienne intro', 'Ancien texte'], [$view->intro, $view->sections[0]->content]);

        $release->setFunctionalIntro('Intro');
        $section->setFunctionalContent('Texte');
        $view = $renderer->buildView($release, PublicationFormat::Functional);
        self::assertSame(['Intro', 'Texte'], [$view->intro, $view->sections[0]->content]);
        self::assertFalse($view->sections[0]->listsTicketSummaries());

        // Sans aucun texte, la section affiche les résumés de ses tickets plutôt qu'un titre seul.
        $section->setFunctionalContent(null)->setCommunicationContent(null)->setDescription(null);
        self::assertStringContainsString('<li>Filtrer</li>', $renderer->renderStorage($release, PublicationFormat::Functional));
    }

    public function testEmailVersionIsOutlookFriendlyAndNeverDoubleEscaped(): void
    {
        $project = $this->createProject();
        $issues = [JiraFixtures::issue('CCS-2', 'Story', 'Filtrer <vite>'), JiraFixtures::issue('CCS-5', 'Bug', 'Date erronée')];
        $this->fakeJiraCloud($issues);
        $release = $this->service(ReleaseImportService::class)->import($project, '10042');
        foreach ($release->getSections() as $section) {
            $section->setFunctionalContent("**Gras** et CCS-2\n- point <script>")->setImpact('Impact *métier*')
                ->setActionRequired('Relancer le poste')->setRisks('Risque')->setValidation('Validé');
        }
        $this->em->flush();

        $renderer = $this->service(ReleaseNoteRenderer::class);
        foreach (PublicationFormat::releaseNoteFormats() as $format) {
            $html = $renderer->renderEmail($release, $format, 'https://wiki.acme/page/1');
            self::assertStringNotContainsString('&lt;p', $html, $format->value . ' : aucun HTML échappé deux fois');
            self::assertStringNotContainsString('<script', $html);
            self::assertStringNotContainsString('class="', $html, 'Styles en ligne uniquement');
            self::assertStringNotContainsString('display:flex', $html);
            self::assertStringContainsString('<table role="presentation"', $html);
            self::assertStringContainsString('https://wiki.acme/page/1', $html);
            self::assertStringContainsString('<p style="margin:0 0 10px 0;">', $html, 'Paragraphes stylés en ligne');
        }
        $functional = $renderer->renderEmail($release, PublicationFormat::Functional);
        self::assertStringContainsString('<strong>Gras</strong>', $functional);
        self::assertMatchesRegularExpression('#href="https://acme\.atlassian\.net/browse/CCS-2">CCS-2</a>#', $functional, 'Numéro de ticket lié vers Jira');
        self::assertStringContainsString('&lt;script&gt;', $functional);
        self::assertStringContainsString('Impacts métier</div><p style="margin:0 0 10px 0;">Impact *métier*</p>', $functional, 'Encadré : texte mis en forme, non échappé');
        $it = $renderer->renderEmail($release, PublicationFormat::It);
        self::assertStringContainsString('Filtrer &lt;vite&gt;', $it, 'Données Jira échappées');
        self::assertStringContainsString('<ol style="margin:0 0 10px 0;padding-left:22px;">', $it, 'Bloc capturé (actions) stylé');
    }
}
