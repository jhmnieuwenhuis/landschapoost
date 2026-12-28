<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\file\FileInterface;
use Drupal\media\MediaInterface;
use Drupal\landschapoost_media\RegionPlaces;
use Drupal\landschapoost_media\SubjectTree;
use Drupal\taxonomy\TermInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The photo pages (document 18, 9.5):
 *
 *   /fotos                       "Alle foto's" first, then one tile per set (Dieren, Gebouwen, …), then Per plaats
 *   /fotos/alle                  every photo of every set together, one gallery
 *   /fotos/gebouwen              one tile per collection, Alle first ("Alle foto's")
 *   /fotos/gebouwen/boerderijen  the collection's gallery (the View of 18 · 9.2)
 *   /fotos/regio                 one tile per plaats, grouped by province (18 · 9.7)
 *   /fotos/regio/diepenheim      the photos taken in that plaats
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
        private readonly RegionPlaces $regionPlaces,
    ) {}
    // #endregion

    // #region overview() — /fotos: "Alle foto's", one tile per set, then Per plaats
    // No photo twice on the page (decided 23 December 2026): the sets choose
    // their covers first, "Alle foto's" last — it can pick from everything.
    public function overview(): array
    {
        $tiles = [];
        $used = [];                            // media IDs already a cover on this page

        foreach ($this->tree->sets() as $set) {
            // A set's tile uses its Alle collection: its cover, and no photos → no tile.
            $alle = $this->tree->alle($set);
            $url = Url::fromRoute('landschapoost_media.subject', ['slug' => $this->tree->slug($set)]);
            if ($alle && ($tile = $this->tile($alle, $set->getName(), $url, $used))) {
                $tiles[] = $tile;
            }
        }

        // Per plaats: after the subjects (18 · 9.7). No photo with a place → no tile.
        $places = $this->regionPlaces->places();
        if ($places) {
            $cover = $this->newestCover($places, $used);
            if ($cover) {
                $used[] = (int) $cover->id();
            }
            $tiles[] = $this->tileFor(
                $cover,
                (string) $this->t('Per plaats'),
                Url::fromRoute('landschapoost_media.region')
            );
        }

        // "Alle foto's" (every photo of every set): the newest of the sets'
        // unused covers. Chosen last, shown first.
        $alles = $this->allAlle();
        if ($alles) {
            array_unshift($tiles, $this->tileFor(
                $this->newestCover($alles, $used),
                (string) $this->t('Alle foto\'s'),
                Url::fromRoute('landschapoost_media.all')
            ));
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
    // No photo twice on the page: the collections choose their covers first,
    // Alle last — it has the most photos, so something is always left.
    public function set(string $slug): array
    {
        $set = $this->findSet($slug);

        $tiles = [];
        $used = [];                            // media IDs already a cover on this page
        foreach ($this->tree->collections($set) as $collection) {
            $tile = $this->tile($collection, $collection->getName(), $this->collectionUrl($set, $collection), $used);
            if ($tile) {
                $tiles[] = $tile;               // empty collections are left out
            }
        }
        $alle = $this->tree->alle($set);
        if ($alle && ($tile = $this->tile($alle, (string) $this->t('Alle foto\'s'), $this->collectionUrl($set, $alle), $used))) {
            array_unshift($tiles, $tile);       // chosen last, shown first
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

    // #region all() — /fotos/alle: every photo of every set, one gallery
    // The gallery View with all the sets' Alle terms at once ("56+67+59…"):
    // the View's contextual filter allows several values, and "Distinct"
    // shows a photo only once even when it's in two sets (document 25).
    public function all(): array
    {
        $ids = array_map(static fn(TermInterface $alle): string => (string) $alle->id(), $this->allAlle());
        if (!$ids) {
            throw new NotFoundHttpException();
        }

        return [
            '#type' => 'view',
            '#name' => 'collection_gallery',
            '#display_id' => 'page_1',
            '#arguments' => [implode('+', $ids)],
            '#cache' => $this->cacheTags(),
        ];
    }
    // #endregion

    // #region region() — /fotos/regio: a tile per plaats, grouped by province
    // Every photo has one plaats, so no photo can show twice here.
    public function region(): array
    {
        $build = ['#cache' => $this->cacheTags()];
        // The map first, above the tiles (document 18, part 10).
        $build['map'] = $this->regionMap();
        foreach ($this->regionPlaces->byProvince() as $province => $places) {
            $tiles = [];
            foreach ($places as $slug => $place) {
                $url = Url::fromRoute('landschapoost_media.place', ['place' => $slug]);
                if ($tile = $this->tile($place, $place->getName(), $url)) {
                    $tiles[] = $tile;
                }
            }
            $build[] = [
                '#theme' => 'landschapoost_tiles',
                '#heading' => $province !== '' ? $province : NULL,
                '#tiles' => $tiles,
            ];
        }
        return $build;
    }
    // #endregion

    // #region regionMap() — the map on /fotos/regio: one marker per plaats
    // Decided 25–26 December 2026: one marker per plaats at its centre point
    // (field_centroid, from the Kadaster), never a photo's own coordinates;
    // pastel background and gemeente lines from the Kadaster. The script
    // (js/region-map.js) gets the markers through drupalSettings.
    // No plaats with a centre yet: no map at all.
    private function regionMap(): array
    {
        $markers = [];
        foreach ($this->regionPlaces->places() as $slug => $place) {
            $centre = $place->hasField('field_centroid') ? $place->get('field_centroid')->first() : NULL;
            if ($centre === NULL || $centre->lat === NULL || $centre->lon === NULL) {
                continue;                          // landschapoost:centres fills it
            }
            $markers[] = [
                'name' => $place->getName(),
                'url' => Url::fromRoute('landschapoost_media.place', ['place' => $slug])->toString(),
                'count' => $this->tree->photoCount($place),
                'lat' => (float) $centre->lat,
                'lon' => (float) $centre->lon,
            ];
        }
        if ($markers === []) {
            return [];
        }

        return [
            '#type' => 'html_tag',
            '#tag' => 'div',
            '#attributes' => [
                'class' => ['lo-region-map'],
                'role' => 'region',
                'aria-label' => (string) $this->t("Kaart met de plaatsen waar de foto's zijn gemaakt"),
            ],
            '#attached' => [
                'library' => ['landschapoost_media/region_map'],
                'drupalSettings' => ['landschapoostRegionMap' => ['markers' => $markers]],
            ],
        ];
    }
    // #endregion

    // #region place() — /fotos/regio/diepenheim: the photos of one plaats
    // The gallery View again, now its display "place" with two filters: the
    // photos in the Alle collections (as on /fotos/alle) that were also taken here.
    public function place(string $place): array
    {
        $term = $this->findPlace($place);

        return [
            '#type' => 'view',
            '#name' => 'collection_gallery',
            '#display_id' => 'place',
            '#arguments' => [implode('+', $this->tree->alleIds()), $term->id()],
            '#cache' => $this->cacheTags(),
        ];
    }

    // The page title: 'Diepenheim, Overijssel'.
    public function placeTitle(string $place): string
    {
        return $this->regionPlaces->title($this->findPlace($place));
    }
    // #endregion

    // #region tile() — one tile: the collection's cover photo, a name, a link
    /**
     * NULL when the collection has no photos at all: the caller leaves it out.
     * No landscape photo: a tile with the name only (decided 23 December 2026).
     *
     * @param int[] $used  media IDs already a cover on this page; this cover is added
     * @return array{label: string, url: string, image: array}|null
     */
    private function tile(TermInterface $collection, string $label, Url $url, array &$used = []): ?array
    {
        if (!$this->tree->hasPhotos($collection)) {
            return NULL;
        }

        // $used: covers already on this page — skipped, and this one added.
        $cover = $this->tree->coverPhoto($collection, $used);
        if ($cover) {
            $used[] = (int) $cover->id();
        }
        return $this->tileFor($cover, $label, $url);
    }

    // The newest cover photo of several collections (or plaatsen) together.
    // Not used on this page yet, if there is one: coverPhoto() gives a used
    // photo back when a collection has no other, so those are the last choice.
    /**
     * @param \Drupal\taxonomy\TermInterface[] $terms
     * @param int[] $used
     */
    private function newestCover(array $terms, array $used): ?MediaInterface
    {
        $covers = array_filter(array_map(
            fn(TermInterface $term): ?MediaInterface => $this->tree->coverPhoto($term, $used),
            $terms,
        ));
        $unused = array_filter($covers, static fn(MediaInterface $cover): bool =>
        !in_array((int) $cover->id(), $used, TRUE));
        $covers = $unused ?: $covers;
        usort($covers, static fn(MediaInterface $a, MediaInterface $b): int =>
        $b->getCreatedTime() <=> $a->getCreatedTime());   // newest first
        return $covers[0] ?? NULL;
    }

    // The tile itself, for a given cover photo (NULL: name only).
    /**
     * @return array{label: string, url: string, image: array}
     */
    private function tileFor(?MediaInterface $cover, string $label, Url $url): array
    {
        $item = $cover?->get('field_media_image')->first();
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

    // The plaats behind /fotos/regio/<plaats>, or "Page not found".
    private function findPlace(string $slug): TermInterface
    {
        return $this->regionPlaces->places()[$slug] ?? throw new NotFoundHttpException();
    }

    // The Alle collection of every set that has one: Dieren › Alle, Gebouwen › Alle, …
    /**
     * @return \Drupal\taxonomy\TermInterface[]
     */
    private function allAlle(): array
    {
        return array_values(array_filter(array_map(
            fn(TermInterface $set): ?TermInterface => $this->tree->alle($set),
            $this->tree->sets(),
        )));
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
