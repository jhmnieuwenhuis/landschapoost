<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media\EventSubscriber;

use Drupal\Core\Routing\LocalRedirectResponse;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\landschapoost_media\ContentAddress;
use Drupal\node\NodeInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Sends a visitor from an earlier address of a hike or information post, or
 * from /node/12, to its address of today (document 18, part 11, piece 5e).
 *
 * So a shared link keeps working, and each page has one address: a search
 * engine doesn't see the same page twice.
 */
final class OldAddressSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly RouteMatchInterface $routeMatch,
        private readonly ContentAddress $address,
    ) {}

    public static function getSubscribedEvents(): array
    {
        // 30: after the router (32) knows which page it is, before the dynamic
        // page cache (27) answers with the stored page.
        return [KernelEvents::REQUEST => ['onRequest', 30]];
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (
            !$event->isMainRequest()
            || !$request->isMethodCacheable()        // only reading a page, never a form that is sent
            || $this->routeMatch->getRouteName() !== 'entity.node.canonical'
        ) {
            return;
        }
        $node = $this->routeMatch->getParameter('node');
        if (!$node instanceof NodeInterface) {
            return;
        }

        $addresses = $this->address->all($node);     // the newest last
        $current = end($addresses);
        $asked = rawurldecode($request->getPathInfo());
        if (!$current || $asked === $current || !in_array($asked, [...$addresses, '/node/' . $node->id()], TRUE)) {
            return;                                  // right already, or not one of ours (/en/…)
        }

        $query = $request->getQueryString();
        // 302, not 301: a browser remembers a 301 for good, and would go round
        // in circles when a subtitle is changed back.
        $response = new LocalRedirectResponse($request->getBasePath() . $current . ($query ? "?$query" : ''), 302);
        $response->addCacheableDependency($node);
        $response->getCacheableMetadata()->addCacheContexts(['url']);
        $event->setResponse($response);
    }
}
