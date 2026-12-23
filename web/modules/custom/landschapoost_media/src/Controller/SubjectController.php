<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\file\FileInterface;
use Drupal\landschapoost_media\SubjectTree;
use Drupal\taxonomy\TermInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The photo pages (document 18, 9.5):
 *
 *   /fotos                       one tile per set (Dieren, Gebouwen, …)
 *   /fotos/gebouwen              one tile per collection, Alle first ("Alle foto's")
 *   /fotos/gebouwen/boerderijen  the collection's gallery (the View of 18 · 9.2)
 *
 * A tile shows the collection's newest landscape photo (decided 23 December
 * 2026) with its name. Terms are found by name, never by ID (SubjectTree).
 */
final class SubjectController extends ControllerBase
{
    // #region constructor
    // ControllerBase builds the controller itself and fills the constructor by
    // type (autowiring) — hence the class-name alias in services.yml.
    public function __construct(
        private readonly SubjectTree $tree,
    ) {}
    // #endregion

    // #region overview() — /fotos: one tile per set
    public function overview(): array
    {
        $tiles = [];
        foreach ($this->tree->sets() as $set) {
            // A set's tile uses its Alle collection: its cover, and no photos → no tile.
            $alle = $this->tree->alle($set);
            $url = Url::fromRoute('landschapoost_media.subject', ['slug' => $this->tree->slug($set)]);
            if ($alle && ($tile = $this->tile($alle, $set->getName(), $url))) {
                $tiles[] = $tile;
            }
        }

        return [
            '#theme' => 'landschapoost_tiles',
            '#tiles' => $tiles,
            '#cache' => $this->cacheTags(),
        ];
    }
    // #endregion

    // #region set() — /fotos/gebouwen: tiles for Alle and the set's collections
    // Alle is one of the tiles, the first (decided 23 December 2026: no
    // embedded gallery). Every tile links to /fotos/<set>/<collection>.
    public function set(string $slug): array
    {
        $set = $this->findSet($slug);

        $tiles = [];
        $alle = $this->tree->alle($set);
        if ($alle && ($tile = $this->tile($alle, (string) $this->t('Alle foto\'s'), $this->collectionUrl($set, $alle)))) {
            $tiles[] = $tile;
        }
        foreach ($this->tree->collections($set) as $collection) {
            $tile = $this->tile($collection, $collection->getName(), $this->collectionUrl($set, $collection));
            if ($tile) {
                $tiles[] = $tile;               // empty collections are left out
            }
        }

        return [
            '#theme' => 'landschapoost_tiles',
            '#tiles' => $tiles,
            '#cache' => $this->cacheTags(),
        ];
    }

    // The page title (the <h1> and the browser tab): the set's name.
    public function setTitle(string $slug): string
    {
        return $this->findSet($slug)->getName();
    }
    // #endregion

    // #region collection() — /fotos/gebouwen/boerderijen: one collection's gallery
    // The same View as /collectie/<ID> (18 · 9.2), embedded with the
    // collection's term as its contextual filter — so the justified rows, the
    // pager and the lightbox come along by themselves (decided 23 December
    // 2026: readable addresses for the collections under Onderwerpen too).
    public function collection(string $slug, string $collection): array
    {
        $term = $this->findCollection($slug, $collection);

        return [
            '#type' => 'view',
            '#name' => 'collection_gallery',
            '#display_id' => 'page_1',
            '#arguments' => [$term->id()],
            '#cache' => $this->cacheTags(),
        ];
    }

    // The page title: the collection's name; for Alle "Alle foto's".
    public function collectionTitle(string $slug, string $collection): string
    {
        $set = $this->findSet($slug);
        $term = $this->findCollection($slug, $collection);
        return $this->tree->alle($set)?->id() === $term->id()
            ? (string) $this->t('Alle foto\'s')
            : $term->getName();
    }
    // #endregion

    // #region tile() — one tile: the collection's cover photo, a name, a link
    /**
     * NULL when the collection has no photos at all: the caller leaves it out.
     * No landscape photo: a tile with the name only (decided 23 December 2026).
     *
     * @return array{label: string, url: string, image: array}|null
     */
    private function tile(TermInterface $collection, string $label, Url $url): ?array
    {
        if (!$this->tree->hasPhotos($collection)) {
            return NULL;
        }

        $item = $this->tree->coverPhoto($collection)?->get('field_media_image')->first();
        $file = $item?->entity;

        return [
            'label' => $label,
            'url' => $url->toString(),
            // The grid's own copy (Large, 480 px AVIF): scaled, never cropped,
            // so the watermark stays whole (18 · 9.4, *The enlarged photo*).
            'image' => $file instanceof FileInterface ? [
                '#theme' => 'image_style',
                '#style_name' => 'large',
                '#uri' => $file->getFileUri(),
                '#width' => $item->width,        // lets Drupal print width and height,
                '#height' => $item->height,      // so the page doesn't jump while loading
                '#alt' => '',                    // decorative: the name under it says it all
                '#attributes' => ['loading' => 'lazy'],
            ] : [],                              // no landscape photo: name only
        ];
    }
    // #endregion

    // #region helpers
    // The set behind the URL, or Drupal's "Page not found".
    private function findSet(string $slug): TermInterface
    {
        return $this->tree->setBySlug($slug) ?? throw new NotFoundHttpException();
    }

    // The collection behind /fotos/<set>/<collection>, or "Page not found".
    private function findCollection(string $slug, string $collection): TermInterface
    {
        return $this->tree->childBySlug($this->findSet($slug), $collection) ?? throw new NotFoundHttpException();
    }

    // The readable address of a collection: /fotos/gebouwen/boerderijen.
    private function collectionUrl(TermInterface $set, TermInterface $collection): Url
    {
        return Url::fromRoute('landschapoost_media.collection', [
            'slug' => $this->tree->slug($set),
            'collection' => $this->tree->slug($collection),
        ]);
    }

    // When Drupal must rebuild these pages: after any term or media change —
    // a new import, a renamed collection, a removed photo.
    // (Not called cache(): ControllerBase already has a cache() of its own.)
    private function cacheTags(): array
    {
        return ['tags' => ['taxonomy_term_list', 'media_list']];
    }
    // #endregion
}
