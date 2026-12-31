<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * API Jira et Confluence désactivées (RNM_ATLASSIAN_API=0) : les écrans qui les appellent sont masqués
 * et leurs adresses (favoris, onglets restés ouverts) renvoient vers l'écran utilisable à la place.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 10)]
final class AtlassianApiListener
{
    /** Route bloquée => route de remplacement (null : tableau de bord). Les deux reçoivent le même « id ». */
    private const ROUTES = [
        'release_new_versions' => 'release_list_import',
        'release_new_import' => 'release_list_import',
        'release_refresh' => 'release_list_update',
        'release_refresh_apply' => 'release_list_update',
        'ticket_add' => 'release_list_update',
        'release_duplicate' => 'release_show',
        'publication_select' => 'release_confluence',
        'publication_confirm' => 'release_confluence',
        'publication_execute' => 'release_confluence',
        'publication_retry' => null,
        'project_check' => 'project_show',
    ];

    public function __construct(
        #[Autowire(param: 'app.atlassian_api')]
        private readonly bool $enabled,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $route = (string) $request->attributes->get('_route');
        if ($this->enabled || !$event->isMainRequest() || (!\array_key_exists($route, self::ROUTES) && !str_starts_with($route, 'connection_'))) {
            return;
        }
        $request->getSession()->getFlashBag()->add('info', 'Les API Jira et Confluence sont désactivées (réglage RNM_ATLASSIAN_API) : cette fonction n\'est pas disponible.');
        $target = self::ROUTES[$route] ?? null;
        $event->setResponse(new RedirectResponse(null === $target
            ? $this->urls->generate('app_dashboard')
            : $this->urls->generate($target, ['id' => $request->attributes->get('id')]), RedirectResponse::HTTP_SEE_OTHER));
    }
}
