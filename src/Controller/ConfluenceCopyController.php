<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Release;
use App\Enum\PublicationFormat;
use App\Service\ReleaseNote\ReleaseNoteRenderer;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Copie d'une release note ou du PV vers une page Confluence, sans API.
 */
final class ConfluenceCopyController extends AbstractAppController
{
    #[Route('/releases/{id}/confluence/{format}', name: 'release_confluence', requirements: ['id' => '\d+', 'format' => 'it|functional|communication|acceptance'], defaults: ['format' => 'it'], methods: ['GET'])]
    public function show(Release $release, string $format, ReleaseNoteRenderer $renderer): Response
    {
        $publicationFormat = PublicationFormat::from($format);
        if (PublicationFormat::AcceptanceReport === $publicationFormat && null === $release->getAcceptanceReport()) {
            return $this->redirectToRoute('acceptance_edit', ['id' => $release->getId()]);
        }
        $formats = PublicationFormat::releaseNoteFormats();
        if (null !== $release->getAcceptanceReport()) {
            $formats[] = PublicationFormat::AcceptanceReport;
        }

        return $this->render('release/confluence.html.twig', [
            'release' => $release,
            'format' => $publicationFormat,
            'formats' => $formats,
            'page_title' => $renderer->pageTitle($release, $publicationFormat),
            'html' => $renderer->renderPaste($release, $publicationFormat),
            'warnings' => $publicationFormat->isReleaseNote() ? $renderer->buildView($release, $publicationFormat)->warnings : [],
        ]);
    }
}
