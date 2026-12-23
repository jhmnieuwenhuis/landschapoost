<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\landschapoost_media\SubjectTree;
use Drupal\taxonomy\TermInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The subject pages: /onderwerpen and /onderwerpen/{slug} (document 18, 9.5).
 *
 * Piece 2: plain lists of links, to prove the routes and the lookups.
 * Piece 3 turns the lists into photo tiles, piece 4 adds the Alle gallery.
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

    // #region overview() — /onderwerpen: one entry per set
    public function overview(): array
    {
        $items = [];
        foreach ($this->tree->sets() as $set) {
            // A set only shows when its Alle has photos (decided 23 December 2026).
            $alle = $this->tree->alle($set);
            if (!$alle || !$this->tree->newestPhoto($alle)) {
                continue;
            }
            $items[] = Link::createFromRoute($set->getName(), 'landschapoost_media.subject', [
                'slug' => $this->tree->slug($set),
            ]);
        }

        return [
            '#theme' => 'item_list',
            '#items' => $items,
            '#empty' => $this->t('Nog geen onderwerpen.'),   // Dutch: visitors see it
            '#cache' => $this->cacheTags(),
        ];
    }
    // #endregion

    // #region set() — /onderwerpen/dieren: the set's Alle, then its collections
    public function set(string $slug): array
    {
        $set = $this->findSet($slug);
        $alle = $this->tree->alle($set);

        $items = [];
        foreach ($this->tree->collections($set) as $collection) {
            if (!$this->tree->newestPhoto($collection)) {
                continue;                       // empty collection: left out
            }
            $items[] = Link::fromTextAndUrl($collection->getName(), $this->galleryUrl($collection));
        }

        return [
            // Piece 4 puts the Alle gallery here; for now a link to its page.
            'alle' => $alle
                ? Link::fromTextAndUrl($this->t('Alle foto\'s'), $this->galleryUrl($alle))->toRenderable()
                : [],
            'collections' => [
                '#theme' => 'item_list',
                '#items' => $items,
            ],
            '#cache' => $this->cacheTags(),
        ];
    }

    // The page title (the <h1> and the browser tab): the set's name.
    public function setTitle(string $slug): string
    {
        return $this->findSet($slug)->getName();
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
    private function cacheTags(): array
    {
        return ['tags' => ['taxonomy_term_list', 'media_list']];
    }
    // #endregion
}
