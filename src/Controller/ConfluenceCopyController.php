<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Release;
use App\Enum\PublicationFormat;
use App\Service\ReleaseNote\ReleaseNoteRenderer;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Copie du PV vers une page Confluence, sans API. Une release note se copie depuis son aperçu.
 */
final class ConfluenceCopyController extends AbstractAppController
{
    #[Route('/releases/{id}/confluence/{format}', name: 'release_confluence', requirements: ['id' => '\d+', 'format' => 'it|functional|acceptance'], defaults: ['format' => 'it'], methods: ['GET'])]
    public function show(Release $release, string $format, ReleaseNoteRenderer $renderer): Response
    {
        $publicationFormat = PublicationFormat::from($format);
        if ($publicationFormat->isReleaseNote()) {
            return $this->redirectToRoute('release_preview', ['id' => $release->getId(), 'format' => $format]);
        }
        if (null === $release->getAcceptanceReport()) {
            return $this->redirectToRoute('acceptance_edit', ['id' => $release->getId()]);
        }

        return $this->render('release/confluence.html.twig', [
            'release' => $release,
            'format' => $publicationFormat,
            'page_title' => $renderer->pageTitle($release, $publicationFormat),
            'html' => $renderer->renderPaste($release, $publicationFormat),
        ]);
    }
}
