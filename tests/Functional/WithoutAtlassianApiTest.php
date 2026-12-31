<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ExternalConnection;
use App\Entity\IssueTypeMapping;
use App\Entity\JiraTicket;
use App\Entity\Project;
use App\Entity\Release;
use App\Enum\AuthenticationType;
use App\Enum\ConnectionProvider;
use App\Enum\DeploymentType;
use App\Enum\SectionCategory;
use App\Service\Http\AtlassianApiClient;
use App\Service\Http\ExternalApiException;
use App\Service\Security\SecretEncryptionService;
use App\Tests\Support\WebTestCaseBase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * RNM_ATLASSIAN_API=0 : import par liste, copie vers Confluence, écrans d'API masqués, aucun appel réseau.
 */
final class WithoutAtlassianApiTest extends WebTestCaseBase
{
    private const LIST = "CCS-1 ; Epic ; Recherche\nCCS-2 ; Story ; Filtrer les contrats ; Terminé\nCCS-4 ; Bug ; Date <erronée> ; En cours";

    protected function setUp(): void
    {
        $_ENV['RNM_ATLASSIAN_API'] = $_SERVER['RNM_ATLASSIAN_API'] = '0';
        parent::setUp();
    }

    protected function tearDown(): void
    {
        self::assertSame([], $this->server->requests, 'Aucun appel à Jira ou Confluence');
        parent::tearDown();
        $_ENV['RNM_ATLASSIAN_API'] = $_SERVER['RNM_ATLASSIAN_API'] = '1';
    }

    private function project(?ExternalConnection $connection = null): Project
    {
        $project = (new Project())->setName('CCS')->setCode('CCS')->setJiraProjectKey('CCS')->setJiraConnection($connection);
        $this->em->persist($project);
        $this->em->persist((new IssueTypeMapping())->setJiraIssueType('Bug')->setSectionTitle('Corrections')->setCategory(SectionCategory::Fix));
        $this->em->persist((new IssueTypeMapping())->setJiraIssueType('Story')->setSectionTitle('Évolutions')->setCategory(SectionCategory::Feature));
        $this->em->flush();

        return $project;
    }

    private function connection(): ExternalConnection
    {
        $connection = (new ExternalConnection())->setName('Jira')->setProvider(ConnectionProvider::Jira)->setDeploymentType(DeploymentType::Server)
            ->setBaseUrl('https://jira.interne.local')->setAuthenticationType(AuthenticationType::Bearer)
            ->setEncryptedSecret(static::getContainer()->get(SecretEncryptionService::class)->encrypt('tok'));
        $this->em->persist($connection);

        return $connection;
    }

    private function createRelease(Project $project, string $content = self::LIST): Release
    {
        $crawler = $this->client->request('GET', '/releases/import/' . $project->getId());
        self::assertResponseIsSuccessful();
        $crawler = $this->client->submit($crawler->selectButton('Analyser la liste')->form(['version' => '2.4.0', 'release_date' => '2026-10-20', 'content' => $content]));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#apercu', 'Regroupement proposé');
        self::assertNull($this->em->getRepository(Release::class)->findOneBy([]), 'L\'aperçu n\'écrit rien');
        $this->client->submit($crawler->selectButton('Créer le brouillon')->form());
        self::assertResponseRedirects();

        return $this->em->getRepository(Release::class)->findOneBy([]);
    }

    public function testImportEditAndCopy(): void
    {
        $release = $this->createRelease($this->project($this->connection()));

        self::assertSame('CCS — version 2.4.0', $release->getTitle());
        self::assertSame('2026-10-20', $release->getReleaseDate()?->format('Y-m-d'));
        self::assertSame(['Recherche', 'Corrections', 'Évolutions'], array_map(static fn ($s) => $s->getTitle(), $release->getSections()->toArray()));

        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="https://jira.interne.local/browse/CCS-2"]');
        self::assertSame(0, $crawler->selectLink('Publier…')->count());
        self::assertSame(0, $crawler->selectLink('⟳ Actualiser depuis Jira')->count());

        foreach (['it', 'functional'] as $format) {
            foreach (['preview/' . $format, 'preview/' . $format . '/storage', 'email/' . $format] as $page) {
                $this->client->request('GET', '/releases/' . $release->getId() . '/' . $page);
                self::assertResponseIsSuccessful($page);
            }
        }
        $crawler = $this->client->request('GET', '/releases/' . $release->getId() . '/confluence/it');
        self::assertResponseRedirects('/releases/' . $release->getId() . '/preview/it');
        $crawler = $this->client->followRedirect();
        self::assertSame('CCS 2.4.0 — Liste des tickets', $crawler->filter('#page-title')->text());
        self::assertSelectorExists('button[data-copy-email="#paste-frame"]');
        $pasted = (string) $crawler->filter('#paste-frame')->attr('srcdoc');
        self::assertStringContainsString('Date &lt;erron', $pasted);
        self::assertStringNotContainsString('ac:', $pasted);
        self::assertStringNotContainsString('seront remplac', $pasted, 'Pas de mention de republication automatique');
        self::assertStringNotContainsString('non livr', $pasted);
        self::assertStringContainsString('<h2>Évolutions (2)</h2>', $pasted);
        self::assertStringContainsString('<h2>Corrections (1)</h2>', $pasted);
        self::assertStringNotContainsString('Priorité', $pasted, 'Colonne sans valeur masquée');
        $this->client->request('GET', '/releases/' . $release->getId() . '/confluence/communication');
        self::assertResponseStatusCodeSame(404);
    }

    public function testCsvFileWithoutConnection(): void
    {
        $project = $this->project();
        $path = (string) tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($path, mb_convert_encoding("Clé;Résumé;Statut\nCCS-7;Relevé généré;Terminé\n", 'Windows-1252', 'UTF-8'));
        $crawler = $this->client->request('GET', '/releases/import/' . $project->getId());
        $form = $crawler->selectButton('Analyser la liste')->form(['version' => '3.0']);
        $this->client->request('POST', $form->getUri(), $form->getPhpValues(), ['file' => new UploadedFile($path, 'jira.csv', null, null, true)]);
        self::assertResponseIsSuccessful();
        $this->client->submit($this->client->getCrawler()->selectButton('Créer le brouillon')->form());
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $ticket = $this->em->getRepository(JiraTicket::class)->findOneBy([]);
        self::assertSame('Relevé généré', $ticket->getSummary());
        self::assertSame('', $ticket->getJiraUrl());
        $this->client->request('GET', '/releases/' . $ticket->getRelease()->getId() . '/preview/it');
        self::assertStringNotContainsString('href=""', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('href=&quot;&quot;', (string) $this->client->getResponse()->getContent());
        @unlink($path);
    }

    public function testXmlAndHtmlFiles(): void
    {
        $project = $this->project();
        foreach (['export.xml' => 5, 'export.html' => 3] as $name => $count) {
            $crawler = $this->client->request('GET', '/releases/import/' . $project->getId());
            self::assertSelectorExists('[data-dropzone] input[type=file][accept*=".xml"][accept*=".html"]');
            $form = $crawler->selectButton('Analyser la liste')->form(['version' => $name]);
            $file = new UploadedFile(__DIR__ . '/../Fixtures/jira/' . $name, $name, null, null, true);
            $this->client->request('POST', $form->getUri(), $form->getPhpValues(), ['file' => $file]);
            self::assertResponseIsSuccessful();
            // La liste convertie, visible et modifiable, sert à la création sans redéposer le fichier.
            $this->client->submit($this->client->getCrawler()->selectButton('Créer le brouillon')->form());
            self::assertResponseRedirects();
            $release = $this->em->getRepository(Release::class)->findOneBy([], ['id' => 'DESC']);
            self::assertCount($count, $release->getTickets());
        }
    }

    public function testComponentAsMainCategory(): void
    {
        $project = $this->project();
        // Réglage du projet et conversion d'un composant (avec espace) depuis les écrans.
        $crawler = $this->client->request('GET', '/projects/' . $project->getId() . '/edit');
        $this->client->submit($crawler->selectButton('Enregistrer')->form(['project[componentGrouping]' => 'primary']));
        self::assertResponseRedirects();
        $crawler = $this->client->request('GET', '/settings/labels/new?source=component');
        $this->client->submit($crawler->selectButton('Enregistrer')->form(['label_mapping[label]' => 'Front Web', 'label_mapping[title]' => 'Espace client']));
        self::assertResponseRedirects('/settings/labels');

        $list = "Clé;Résumé;Type;Statut;Composants;Étiquettes\n"
            . "CCS-1;Accueil;Story;Terminé;Front Web;\nCCS-2;Payer en ligne;Story;Terminé;Front Web;paiement\nCCS-3;Relevé faux;Bug;Terminé;;\n";
        $release = $this->createRelease($project, $list);
        $id = $release->getId();
        self::assertSame([['Espace client', 'Espace client'], ['Espace client', 'paiement'], [null, 'Corrections']],
            array_map(static fn ($s) => [$s->getGroupTitle(), $s->getTitle()], $release->getSections()->toArray()));

        $this->client->request('GET', '/releases/' . $id);
        self::assertSelectorTextContains('.section-list', 'Composant front web › paiement');
        self::assertSelectorTextContains('.section-list select', 'Espace client › paiement');
        $crawler = $this->client->request('GET', '/releases/' . $id . '/preview/it?par=composant');
        self::assertSelectorTextContains('.view-switch .active', 'Par composant');
        $titles = $crawler->filter('.preview-frame h2')->each(static fn ($h) => $h->text());
        self::assertSame(['Espace client (2)', 'Sans composant (1)', 'Tous les tickets (3)'], $titles);
        self::assertStringContainsString('Tous les tickets (3)', (string) $crawler->filter('#paste-frame')->attr('srcdoc'));
        foreach (['functional' => ['<h2>Espace client</h2>', '<h3>paiement</h3>', '<h2>Corrections</h2>'], 'it' => ['<h2>Espace client (2)</h2>', '<h2>Corrections (1)</h2>']] as $format => $expected) {
            $crawler = $this->client->request('GET', '/releases/' . $id . '/preview/' . $format);
            $html = (string) preg_replace('/ style="[^"]*"/', '', (string) $crawler->filter('#paste-frame')->attr('srcdoc'));
            foreach ($expected as $text) {
                self::assertStringContainsString($text, $html);
            }
            self::assertStringNotContainsString('<h3>Espace client</h3>', $html);
            foreach (['preview', 'email'] as $page) {
                $this->client->request('GET', '/releases/' . $id . '/' . $page . '/' . $format);
                self::assertResponseIsSuccessful();
                self::assertStringContainsString('Espace client', html_entity_decode((string) $this->client->getResponse()->getContent()));
            }
        }

        // Un nouveau ticket rejoint la section existante ; une nouvelle étiquette crée une section du même composant.
        $crawler = $this->client->request('GET', '/releases/' . $id . '/import');
        $this->client->submit($crawler->filter('textarea[name=content]')->closest('form')->form(['content' => "Clé;Résumé;Type;Composants;Étiquettes\nCCS-4;Rembourser;Story;Front Web;paiement\nCCS-5;Alerter;Story;Front Web;alerte"]));
        $this->client->submit($this->client->getCrawler()->selectButton('Appliquer les changements')->form());
        self::assertResponseRedirects();
        $this->em->clear();
        $sections = $this->em->getRepository(Release::class)->find($id)->getSections();
        self::assertSame(['Espace client' => 1, 'paiement' => 2, 'Corrections' => 1, 'alerte' => 1],
            array_combine($sections->map(static fn ($s) => $s->getTitle())->toArray(), $sections->map(static fn ($s) => $s->getTickets()->count())->toArray()));
        self::assertSame('Espace client', $sections->last()->getGroupTitle());
    }

    public function testInvalidAndExistingVersion(): void
    {
        $project = $this->project();
        $this->createRelease($project);
        $crawler = $this->client->request('GET', '/releases/import/' . $project->getId());
        $form = $crawler->selectButton('Analyser la liste');

        $this->client->submit($form->form(['version' => '2.4.0', 'content' => 'CCS-9 Autre']));
        self::assertSelectorTextContains('.alert-info', 'existe déjà');
        $this->client->submit($form->form(['version' => '', 'content' => "CCS-9 Texte à garder"]));
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Texte à garder', $this->client->getCrawler()->filter('textarea')->text());
        self::assertCount(1, $this->em->getRepository(Release::class)->findAll());
    }

    public function testUpdateKeepsEditorialWork(): void
    {
        $release = $this->createRelease($this->project());
        $id = $release->getId();
        $fixes = $release->findTicketByKey('CCS-4')->getSection();
        $fixes->setTitle('Mes corrections')->addTicket($release->findTicketByKey('CCS-2'));
        $this->em->flush();

        $crawler = $this->client->request('GET', '/releases/' . $id . '/import');
        $crawler = $this->client->submit($crawler->selectButton('Analyser la liste')->form(['content' => "CCS-2 Filtrer les contrats\nCCS-4 ; Date corrigée ; Terminé\nCCS-5 ; Bug ; Nouveau bug\nCCS-6 ; Task ; Ménage"]));
        self::assertSelectorTextContains('#apercu', '1 ticket(s) inchangé(s)');
        $this->em->clear();
        self::assertSame('Date <erronée>', $this->em->find(Release::class, $id)->findTicketByKey('CCS-4')->getSummary(), 'L\'aperçu n\'écrit rien');
        $this->client->submit($crawler->selectButton('Appliquer les changements')->form());
        self::assertResponseRedirects();

        $this->em->clear();
        $release = $this->em->find(Release::class, $id);
        self::assertCount(5, $release->getTickets());
        self::assertSame(['Terminé', 'Mes corrections'], [$release->findTicketByKey('CCS-2')->getStatus(), $release->findTicketByKey('CCS-2')->getSection()->getTitle()], 'Statut absent de la liste et classement manuel conservés');
        self::assertSame(['Date corrigée', 'Bug', true], [$release->findTicketByKey('CCS-4')->getSummary(), $release->findTicketByKey('CCS-4')->getIssueType(), $release->findTicketByKey('CCS-4')->isDone()]);
        self::assertSame('Mes corrections', $release->findTicketByKey('CCS-5')->getSection()->getTitle());
        self::assertNotNull($release->findTicketByKey('CCS-6')->getSection());
        self::assertNotNull($release->findTicketByKey('CCS-1'), 'Ticket absent de la liste conservé');
    }

    public function testAcceptanceReportUsesImportedTickets(): void
    {
        $release = $this->createRelease($this->project());
        $crawler = $this->client->request('GET', '/releases/' . $release->getId() . '/acceptance');
        $this->client->submit($crawler->selectButton('Créer le PV de recette')->form());
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $report = $this->em->find(Release::class, $release->getId())->getAcceptanceReport();
        self::assertSame(['CCS-2'], array_column($report->getScopeItems(), 'key'));
        self::assertSame(['CCS-4'], array_column($report->getAnomalyItems(), 'key'));
        self::assertStringContainsString('CCS-4', (string) $report->getReserves());
        $this->client->request('GET', '/releases/' . $release->getId() . '/confluence/acceptance');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/releases/' . $release->getId() . '/acceptance/preview');
        self::assertResponseIsSuccessful();
    }

    public function testApiScreensAreHiddenAndRedirected(): void
    {
        $connection = $this->connection();
        $project = $this->project($connection);
        $release = $this->createRelease($project);
        $id = $release->getId();

        foreach (['/', '/projects', '/projects/new', '/projects/' . $project->getId(), '/projects/' . $project->getId() . '/edit', '/releases', '/releases/new', '/releases/' . $id, '/releases/' . $id . '/publications'] as $page) {
            $this->client->request('GET', $page);
            self::assertResponseIsSuccessful($page);
            self::assertSelectorNotExists('a[href^="/connections"]', $page);
            self::assertSelectorNotExists('a[href$="/publish"]', $page);
        }
        foreach ([
            '/connections' => '/',
            '/releases/new/' . $project->getId() => '/releases/import/' . $project->getId(),
            '/releases/' . $id . '/refresh' => '/releases/' . $id . '/import',
            '/releases/' . $id . '/publish' => '/releases/' . $id . '/confluence',
            '/releases/' . $id . '/duplicate' => '/releases/' . $id,
        ] as $from => $to) {
            $this->client->request('GET', $from);
            self::assertResponseRedirects($to, null, $from);
        }

        $this->expectException(ExternalApiException::class);
        static::getContainer()->get(AtlassianApiClient::class)->get($connection, '/rest/api/2/myself');
    }
}
