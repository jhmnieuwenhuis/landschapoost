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
 * The subject pages: /onderwerpen and /onderwerpen/{slug} (document 18, 9.5).
 *
 * /onderwerpen          one tile per set (Dieren, Gebouwen, …)
 * /onderwerpen/dieren   the set's collections as tiles, then its Alle gallery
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

    // #region overview() — /onderwerpen: one tile per set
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

    // #region set() — /onderwerpen/dieren: the set's collections, then its Alle gallery
    public function set(string $slug): array
    {
        $set = $this->findSet($slug);
        $alle = $this->tree->alle($set);

        $tiles = [];
        foreach ($this->tree->collections($set) as $collection) {
            $tile = $this->tile($collection, $collection->getName(), $this->galleryUrl($collection));
            if ($tile) {
                $tiles[] = $tile;               // empty collections are left out
            }
        }

        return [
            // The set's other collections first, as tiles: they stay at the top
            // however many photos Alle has (decided 23 December 2026).
            'collections' => [
                '#theme' => 'landschapoost_tiles',
                '#tiles' => $tiles,
                '#heading' => $tiles ? $this->t('Collecties') : NULL,   // Dutch: visitors see it
            ],
            // Then the Alle collection as the set's main gallery: the same View
            // as /collectie/<ID> (18 · 9.2), embedded with the Alle term as its
            // contextual filter — so the justified rows, the pager and the
            // lightbox come along by themselves.
            'alle' => $alle ? [
                'heading' => [
                    '#type' => 'html_tag',
                    '#tag' => 'h2',
                    '#value' => $this->t('Alle foto\'s'),               // Dutch: visitors see it
                    '#attributes' => ['class' => ['lo-tiles__heading']],
                ],
                'gallery' => [
                    '#type' => 'view',
                    '#name' => 'collection_gallery',
                    '#display_id' => 'page_1',
                    '#arguments' => [$alle->id()],
                ],
            ] : [],
            '#cache' => $this->cacheTags(),
        ];
    }

    // The page title (the <h1> and the browser tab): the set's name.
    public function setTitle(string $slug): string
    {
        return $this->findSet($slug)->getName();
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

    // The existing gallery page of one collection (the View of 18 · 9.2).
    private function galleryUrl(TermInterface $collection): Url
    {
        return Url::fromUserInput('/collectie/' . $collection->id());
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
