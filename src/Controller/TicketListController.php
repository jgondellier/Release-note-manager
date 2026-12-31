<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Project;
use App\Entity\Release;
use App\Service\ReleaseNote\ReleaseAlreadyExistsException;
use App\Service\TicketList\JiraExportConverter;
use App\Service\TicketList\TicketListImportService;
use App\Service\TicketList\TicketListParser;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Tickets importés sans API Jira : export Jira (XML, HTML, CSV) déposé ou liste collée. L'aperçu et la confirmation partagent le
 * même formulaire : le contenu analysé reste dans la page, rien n'est mémorisé côté serveur.
 */
#[Route('/releases')]
final class TicketListController extends AbstractAppController
{
    private const MAX_BYTES = 5_000_000;
    /** Un export XML ou HTML contient aussi commentaires et champs inutiles, retirés à la lecture. */
    private const MAX_FILE_BYTES = 30_000_000;

    public function __construct(private readonly TicketListImportService $service, private readonly JiraExportConverter $converter)
    {
    }

    /** Nouvelle release (« id » : projet). */
    #[Route('/import/{id}', name: 'release_list_import', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function import(Request $request, Project $project): Response
    {
        if (!$project->isActive()) {
            $this->addFlash('warning', 'Projet désactivé : réactivez-le pour y créer une release.');

            return $this->redirectToRoute('project_show', ['id' => $project->getId()]);
        }
        $payload = $request->getPayload();
        $data = [
            'version' => trim($payload->getString('version')),
            'release_date' => $payload->getString('release_date'),
            'title' => trim($payload->getString('title')),
            'content' => $payload->getString('content'),
            'all_done' => $payload->getBoolean('all_done'),
        ];
        $list = $preview = $error = $existing = null;
        $notices = [];

        if ($request->isMethod('POST')) {
            $this->assertCsrf($request, 'list-import-' . $project->getId());
            try {
                ['content' => $data['content'], 'warnings' => $notices] = $this->content($request);
                if ('' === $data['version'] || mb_strlen($data['version']) > 100) {
                    throw new \InvalidArgumentException('Indiquez le nom de la version (100 caractères au plus).');
                }
                if (mb_strlen($data['title']) > 255) {
                    throw new \InvalidArgumentException('Le titre est limité à 255 caractères.');
                }
                $date = '' === $data['release_date'] ? null : \DateTimeImmutable::createFromFormat('!Y-m-d', $data['release_date']);
                if (false === $date) {
                    throw new \InvalidArgumentException('Date de mise en production invalide.');
                }
                $existing = $this->service->findExisting($project, $data['version']);
                if (null === $existing) {
                    $list = $this->service->read($project, $data['content'], $data['all_done']);
                    $preview = $this->service->preview($project, $data['version'], $date, $list);
                    if ('import' === $payload->getString('action')) {
                        $release = $this->service->import($project, $preview, $data['title']);
                        $this->addFlash('success', sprintf('Release note créée en brouillon : %d ticket(s) importé(s) dans %d section(s).', $release->getTickets()->count(), $release->getSections()->count()));

                        return $this->redirectToRoute('release_show', ['id' => $release->getId()]);
                    }
                }
            } catch (ReleaseAlreadyExistsException $e) {
                $existing = $e->existing;
            } catch (\InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
        }

        return $this->render('ticket_list/import.html.twig', [
            'project' => $project,
            'data' => $data,
            'list' => $list,
            'notices' => $notices,
            'max_file_bytes' => self::maxFileBytes(),
            'preview' => $preview,
            'existing' => $existing,
            'error' => $error,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /** Ajout et mise à jour des tickets d'une release existante. */
    #[Route('/{id}/import', name: 'release_list_update', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function update(Request $request, Release $release): Response
    {
        if ($release->isArchived()) {
            $this->addFlash('warning', 'Release archivée : désarchivez-la pour la modifier.');

            return $this->redirectToRoute('release_show', ['id' => $release->getId()]);
        }
        $project = $release->getProject();
        \assert(null !== $project);
        $data = ['content' => $request->getPayload()->getString('content'), 'all_done' => $request->getPayload()->getBoolean('all_done')];
        $list = $plan = $error = null;
        $notices = [];

        if ($request->isMethod('POST')) {
            $this->assertCsrf($request, 'list-update-' . $release->getId());
            try {
                ['content' => $data['content'], 'warnings' => $notices] = $this->content($request);
                $list = $this->service->read($project, $data['content'], $data['all_done']);
                if ([] === $list->issues) {
                    throw new \InvalidArgumentException('Aucun ticket reconnu dans la liste. ' . implode(' ', $list->warnings));
                }
                if ('import' === $request->getPayload()->getString('action')) {
                    $plan = $this->service->applyUpdate($release, $list);
                    $this->addFlash('success', sprintf('%d ticket(s) ajouté(s), %d mis à jour, %d inchangé(s). Les textes et le classement n\'ont pas été modifiés.', \count($plan->added), \count($plan->updated), $plan->unchanged));

                    return $this->redirectToRoute('release_show', ['id' => $release->getId()]);
                }
                $plan = $this->service->planUpdate($release, $list);
            } catch (\InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
        }

        return $this->render('ticket_list/update.html.twig', [
            'release' => $release,
            'project' => $project,
            'data' => $data,
            'list' => $list,
            'notices' => $notices,
            'max_file_bytes' => self::maxFileBytes(),
            'plan' => $plan,
            'error' => $error,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * Contenu du fichier déposé (prioritaire) ou de la zone de texte, en UTF-8 ; exports XML et HTML convertis en tableau.
     *
     * @return array{content: string, warnings: list<string>}
     */
    private function content(Request $request): array
    {
        $file = $request->files->get('file');
        $content = $request->getPayload()->getString('content');
        if ($file instanceof UploadedFile) {
            if (\in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || (int) $file->getSize() > self::maxFileBytes()) {
                throw new \InvalidArgumentException(sprintf('Fichier trop volumineux (%d Mo au plus) : exportez moins de tickets, ou augmentez upload_max_filesize et post_max_size dans php.ini.', intdiv(self::maxFileBytes(), 1024 * 1024)));
            }
            if (!$file->isValid()) {
                throw new \InvalidArgumentException('Fichier non reçu : ' . $file->getErrorMessage());
            }
            $content = $file->getContent();
        }
        $converted = $this->converter->convert(TicketListParser::toUtf8($content));
        if (\strlen($converted['content']) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('Liste trop volumineuse (5 Mo au plus) : exportez moins de tickets ou de colonnes.');
        }

        return $converted;
    }

    /** Limite de l'application ou de PHP (upload_max_filesize, post_max_size), la plus basse. */
    private static function maxFileBytes(): int
    {
        return (int) min(self::MAX_FILE_BYTES, UploadedFile::getMaxFilesize());
    }
}
