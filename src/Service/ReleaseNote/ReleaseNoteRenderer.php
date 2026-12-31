<?php

declare(strict_types=1);

namespace App\Service\ReleaseNote;

use App\Entity\Release;
use App\Enum\PublicationFormat;
use App\Enum\PublicationTarget;
use App\Service\ReleaseNote\Dto\ReleaseNoteView;
use Twig\Environment;

/**
 * Rendu des formats :
 * - HTML web (aperçu, styles riches) : templates/render/web/<format>.html.twig ;
 * - format de stockage Confluence (XHTML + macros ac:*, compatible Cloud et Server/DC) :
 *   templates/render/confluence/<format>.xml.twig. Aucun CSS n'y est utilisé : la mise
 *   en forme repose sur les macros natives (panel, info, note, status, toc, expand).
 */
class ReleaseNoteRenderer
{
    public function __construct(
        private readonly Environment $twig,
        private readonly ReleaseNoteViewBuilder $viewBuilder,
        private readonly TextFormatter $formatter,
        private readonly ConfluencePasteConverter $pasteConverter,
        private readonly PreviewPasteConverter $previewPasteConverter,
    ) {
    }

    public function buildView(Release $release, PublicationFormat $format): ReleaseNoteView
    {
        return $this->viewBuilder->build($release, $format);
    }

    /** @param bool $byComponent liste des tickets : un tableau par composant puis un tableau complet, au lieu des catégories */
    public function renderWeb(Release $release, PublicationFormat $format, bool $byComponent = false): string
    {
        return $this->formatter->withTicketLinks($release, fn () => $this->twig->render(sprintf('render/web/%s.html.twig', $format->value), ['by_component' => $byComponent] + $this->context($release, $format)));
    }

    /** @return array<string, mixed> */
    private function context(Release $release, PublicationFormat $format): array
    {
        if (PublicationFormat::AcceptanceReport === $format) {
            $report = $release->getAcceptanceReport();
            if (null === $report) {
                throw new \RuntimeException('Aucun PV de recette n\'existe pour cette release.');
            }
            $anomalies = $report->getAnomalyItems();

            $done = array_values(array_filter($anomalies, static fn (array $a) => 'done' === ($a['statusCategory'] ?? null)));
            $open = array_values(array_filter($anomalies, static fn (array $a) => 'done' !== ($a['statusCategory'] ?? null)));

            return [
                'pv' => $report,
                'release' => $release,
                'anomalies_done' => \count($done),
                'anomalies_done_list' => $done,
                'anomalies_open_list' => $open,
                'anomalies_linked' => \count(array_filter($anomalies, static fn (array $a) => 'linked' === ($a['origin'] ?? 'version'))),
            ];
        }

        return ['doc' => $this->buildView($release, $format)];
    }

    /**
     * Version e-mail (HTML autonome, styles en ligne, mise en page en tableaux compatible Outlook).
     *
     * @param string|null $webUrl lien vers la page publiée (Confluence), ajouté en fin de message
     */
    public function renderEmail(Release $release, PublicationFormat $format, ?string $webUrl = null): string
    {
        if (PublicationFormat::AcceptanceReport === $format) {
            throw new \InvalidArgumentException('Le PV de recette n\'a pas de version e-mail.');
        }

        return $this->formatter->withTicketLinks($release, fn () => $this->twig->render('render/email/release_note.html.twig', [
            'doc' => $this->buildView($release, $format),
            'subject' => $this->pageTitle($release, $format),
            'web_url' => $webUrl,
        ]));
    }

    /** Version à coller à la main dans l'éditeur Confluence : l'aperçu pour une release note, le format de stockage sans macro pour le PV. */
    public function renderPaste(Release $release, PublicationFormat $format, bool $byComponent = false): string
    {
        if ($format->isReleaseNote()) {
            return $this->previewPasteConverter->convert($this->renderWeb($release, $format, $byComponent));
        }

        return $this->pasteConverter->convert($this->renderStorage($release, $format, true));
    }

    /** @param bool $paste contenu destiné à un collage : pas de mention de republication automatique */
    public function renderStorage(Release $release, PublicationFormat $format, bool $paste = false): string
    {
        $xml = $this->formatter->withTicketLinks($release, fn () => $this->twig->render(sprintf('render/confluence/%s.xml.twig', $format->value), ['paste' => $paste] + $this->context($release, $format)));
        // Compactage : supprime l'indentation des templates (retours à la ligne entre balises) en
        // conservant les espaces significatifs entre éléments en ligne (badges, coche + libellé…).
        $xml = (string) preg_replace('/>[ \t]*\R\s*</u', '><', trim($xml));

        $this->assertWellFormed($xml);

        return $xml;
    }

    /** Titre de page Confluence : stable (projet + version + format) pour éviter les doublons. */
    public function pageTitle(Release $release, PublicationFormat $format): string
    {
        $project = $release->getProject();

        return mb_substr(sprintf('%s %s — %s', $project?->getName() ?? '', $release->getJiraVersionName(), $format->pageSuffix()), 0, 255);
    }

    /** Titre de la page de regroupement : stable (projet + version) et distinct des pages de format. */
    public function containerTitle(Release $release): string
    {
        $project = $release->getProject();

        return mb_substr(sprintf('%s %s — Release notes', $project?->getName() ?? '', $release->getJiraVersionName()), 0, 255);
    }

    /** Année de MEP utilisée pour classer la page d'un format (date de MEP du PV pour le PV). */
    public function mepYear(Release $release, PublicationFormat $format): int
    {
        $mep = PublicationFormat::AcceptanceReport === $format ? $release->getAcceptanceReport()?->getMepDate() : null;

        return null !== $mep ? (int) $mep->format('Y') : $release->getMepYear();
    }

    /**
     * Titre de la page d'année (unique dans l'espace Confluence) : projet + année, avec la mention
     * « PV de recette » pour celle placée sous la page parente dédiée aux PV.
     */
    public function yearPageTitle(Release $release, int $year, bool $acceptanceParent): string
    {
        $name = $release->getProject()?->getName() ?? '';

        return mb_substr($acceptanceParent ? sprintf('%s — PV de recette %d', $name, $year) : sprintf('%s — %d', $name, $year), 0, 255);
    }

    public function renderYearStorage(Release $release, int $year, bool $acceptanceParent): string
    {
        $xml = $this->twig->render('render/confluence/year.xml.twig', [
            'project' => $release->getProject(),
            'year' => $year,
            'title' => $this->yearPageTitle($release, $year, $acceptanceParent),
            'acceptance' => $acceptanceParent,
        ]);
        $xml = (string) preg_replace('/>[ \t]*\R\s*</u', '><', trim($xml));
        $this->assertWellFormed($xml);

        return $xml;
    }

    /** Contenu de la page de regroupement (liste automatique des pages enfants). */
    public function renderContainerStorage(Release $release, PublicationTarget $target): string
    {
        $project = $release->getProject();
        $xml = $this->twig->render('render/confluence/container.xml.twig', [
            'release' => $release,
            // Le PV n'est listé que s'il est rangé sous cette page (pas de page parente dédiée).
            'pv_in_container' => null !== $release->getAcceptanceReport() && null === $project?->getConfluenceAcceptanceParentPageId($target),
        ]);
        $xml = (string) preg_replace('/>[ \t]*\R\s*</u', '><', trim($xml));
        $this->assertWellFormed($xml);

        return $xml;
    }

    public function contentHash(string $title, string $storage): string
    {
        return hash('sha256', $title . "\n" . $storage);
    }

    /**
     * Vérifie que le contenu est un XHTML bien formé (sinon Confluence le rejetterait).
     *
     * @throws \RuntimeException
     */
    public function assertWellFormed(string $storage): void
    {
        $previous = libxml_use_internal_errors(true);
        $document = new \DOMDocument();
        $ok = $document->loadXML(
            '<root xmlns:ac="http://atlassian.com/content" xmlns:ri="http://atlassian.com/resource/identifier">' . $storage . '</root>',
            LIBXML_NONET
        );
        $errors = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$ok || [] !== $errors) {
            $first = $errors[0] ?? null;
            throw new \RuntimeException(sprintf('Contenu Confluence mal formé%s.', null !== $first ? ' : ' . trim($first->message) : ''));
        }
    }
}
