<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media;

use Drupal\Core\Breadcrumb\Breadcrumb;
use Drupal\Core\Breadcrumb\BreadcrumbBuilderInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Link;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\taxonomy\TermInterface;

/**
 * Breadcrumbs that follow the Onderwerpen tree (document 18, 9.5, piece 3b).
 *
 * Drupal's own breadcrumb only cuts the address at each "/"; this one walks
 * up the terms, so it also works for /collectie/<ID>:
 *
 *   /fotos/dieren          Home › Foto's
 *   /fotos/alle            Home › Foto's
 *   /fotos/dieren/koeien   Home › Foto's › Dieren
 *   /fotos/regio           Home › Foto's
 *   /fotos/regio/laren     Home › Foto's › Per plaats
 *   /collectie/64          Home › Foto's › Dieren      (Koeien, in Dieren)
 *
 * The current page itself is left out, as in Drupal's own breadcrumb.
 * Collections outside Onderwerpen (Wandelingen, Info) are left to Drupal.
 */
final class SubjectBreadcrumb implements BreadcrumbBuilderInterface
{
    use StringTranslationTrait;   // $this->t(): "Home" in the visitor's language

    // #region constants and constructor
    private const SUBJECT_ROUTE = 'landschapoost_media.subject';         // /fotos/{slug}
    private const COLLECTION_ROUTE = 'landschapoost_media.collection';   // /fotos/{slug}/{collection}
    private const ALL_ROUTE = 'landschapoost_media.all';                 // /fotos/alle
    private const REGION_ROUTE = 'landschapoost_media.region';           // /fotos/regio
    private const PLACE_ROUTE = 'landschapoost_media.place';             // /fotos/regio/{place}
    private const GALLERY_ROUTE = 'view.collection_gallery.page_1';      // /collectie/{term ID}

    public function __construct(
        private readonly SubjectTree $tree,
        private readonly EntityTypeManagerInterface $entityTypeManager,
    ) {}
    // #endregion

    // #region applies() — is this a page we make the breadcrumb for?
    // Drupal asks every breadcrumb builder in order of priority; the first
    // that says TRUE builds it. FALSE leaves the page to the next one.
    public function applies(RouteMatchInterface $route_match, ?CacheableMetadata $cacheable_metadata = NULL): bool
    {
        // The answer depends on the route (and its term), so Drupal must cache it per route.
        $cacheable_metadata?->addCacheContexts(['route']);

        return match ($route_match->getRouteName()) {
            self::SUBJECT_ROUTE, self::COLLECTION_ROUTE, self::ALL_ROUTE,
            self::REGION_ROUTE, self::PLACE_ROUTE => TRUE,
            self::GALLERY_ROUTE => $this->setOfGallery($route_match) !== NULL,
            default => FALSE,
        };
    }
    // #endregion

    // #region build() — Home › Foto's (› set)
    public function build(RouteMatchInterface $route_match): Breadcrumb
    {
        $breadcrumb = new Breadcrumb();
        $breadcrumb->addLink(Link::createFromRoute($this->t('Home'), '<front>'));
        $breadcrumb->addLink(Link::createFromRoute($this->t("Foto's"), 'landschapoost_media.subjects'));

        // On a collection page: also the set it belongs to.
        $set = match ($route_match->getRouteName()) {
            self::COLLECTION_ROUTE => $this->tree->setBySlug((string) $route_match->getRawParameter('slug')),
            self::GALLERY_ROUTE => $this->setOfGallery($route_match),
            default => NULL,
        };
        if ($set) {
            $breadcrumb->addLink(Link::createFromRoute($set->getName(), self::SUBJECT_ROUTE, [
                'slug' => $this->tree->slug($set),
            ]));
        }

        // On a plaats page: also Per plaats.
        if ($route_match->getRouteName() === self::PLACE_ROUTE) {
            $breadcrumb->addLink(Link::createFromRoute($this->t('Per plaats'), self::REGION_ROUTE));
        }

        // Rebuild per page, and when terms change (a renamed set or collection).
        $breadcrumb->addCacheContexts(['route']);
        $breadcrumb->addCacheTags(['taxonomy_term_list']);
        return $breadcrumb;
    }
    // #endregion

    // #region setOfGallery() — the set of the collection a /collectie page shows
    // /collectie/64 → term 64 (Koeien) → its set (Dieren). NULL when the term
    // doesn't exist or isn't a collection under Onderwerpen.
    private function setOfGallery(RouteMatchInterface $route_match): ?TermInterface
    {
        // Views passes the first contextual filter value as the route parameter arg_0.
        $tid = $route_match->getRawParameter('arg_0');
        if (!is_numeric($tid)) {
            return NULL;
        }
        $term = $this->entityTypeManager->getStorage('taxonomy_term')->load((int) $tid);
        return $term instanceof TermInterface ? $this->tree->setOf($term) : NULL;
    }
    // #endregion
}
