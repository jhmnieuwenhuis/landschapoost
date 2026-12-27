<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media\Hook;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Url;
use Drupal\file\FileInterface;
use Drupal\image\ImageStyleInterface;
use Drupal\landschapoost_media\RoutePoints;
use Drupal\link\LinkItemInterface;
use Drupal\media\MediaInterface;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\TermInterface;

/**
 * The page of a hike and of an information post (document 18, part 11, piece 4).
 *
 * Prepares everything the template prints as plain values:
 * templates/landschapoost-page.html.twig.
 */
final class PageHooks
{
    // #region constants and constructor
    // The copies of the big photo; the browser picks (the same as the lightbox).
    // They only scale, never crop: the watermark stays (document 18, 9.4).
    private const PHOTO_STYLES = ['lightbox_1280', 'lightbox', 'lightbox_2560'];

    // How many photos of the collection the page shows. The same number as the
    // pager of the display "page_photos" in the View "Collectie galerij".
    private const PHOTOS_SHOWN = 8;

    public function __construct(
        private readonly EntityTypeManagerInterface $entityTypeManager,
        private readonly DateFormatterInterface $dateFormatter,
    ) {}
    // #endregion

    // #region theme() — one template for both content types
    /**
     * Implements hook_theme().
     */
    // Drupal suggests node__hike__full by itself (content type + view mode).
    // Both names point to the same file; a part a content type doesn't have
    // (the facts of an information post) is simply empty.
    #[Hook('theme')]
    public function theme(): array
    {
        $page = ['base hook' => 'node', 'template' => 'landschapoost-page'];
        return [
            'node__hike__full' => $page,
            'node__information__full' => $page,
        ];
    }
    // #endregion

    // #region preprocessNode() — the values for the template
    /**
     * Implements hook_preprocess_node().
     */
    // Adds one variable, page:
    //   created = '14 maart 2027'    changed = '20 maart 2027'
    //   photo   = ['src', 'srcset', 'width', 'height', 'alt'], or NULL
    //   facts     = [['label' => 'Afstand', 'value' => '8,5 km'], …]
    //   practical = [['label' => 'Parkeren', 'value' => 'Bij de kerk'], …]
    //   links     = [['label' => 'GPX-bestand', 'url' => '/sites/…', 'size' => '84 kB', 'download' => TRUE], …]
    //   gallery   = ['view' => render array, 'url' => '/collectie/64', 'count' => 43], or NULL
    //   route     = '/sites/…/route.gpx' for the map, or NULL
    //   points    = '[{"type":"parking","label":"Parkeren","lat":…,"lon":…,"text":"…"}, …]' for the map
    #[Hook('preprocess_node')]
    public function preprocessNode(array &$variables): void
    {
        $node = $variables['node'] ?? NULL;
        if (
            !$node instanceof NodeInterface
            || !in_array($node->bundle(), ['hike', 'information'], TRUE)
            || ($variables['view_mode'] ?? '') !== 'full'
        ) {
            return;
        }

        // Collects what the page depends on: when a photo or a term changes,
        // Drupal throws the cached page away.
        $cache = CacheableMetadata::createFromRenderArray($variables);
        $isHike = $node->bundle() === 'hike';   // an information post has no facts, info or links

        $variables['page'] = [
            'created' => $this->dateFormatter->format((int) $node->getCreatedTime(), 'custom', 'j F Y'),
            'changed' => $this->dateFormatter->format((int) $node->getChangedTime(), 'custom', 'j F Y'),
            'photo' => $this->photo($node, $cache),
            'facts' => $isHike ? $this->facts($node, $cache) : [],
            'gallery' => $this->gallery($node, $cache),
            'practical' => $isHike ? $this->practical($node) : [],
            'links' => $isHike ? $this->links($node, $cache) : [],
            'route' => $isHike ? $this->route($node) : NULL,
            'points' => $isHike ? $this->points($node) : '[]',
        ];

        $cache->applyTo($variables);
    }
    // #endregion

    // #region facts() — the box next to the text
    /**
     * The filled-in facts of a hike, in the order of the page.
     *
     * @return array<int, array{label: string, value: string}>
     */
    private function facts(NodeInterface $node, CacheableMetadata $cache): array
    {
        return $this->rows($node, [
            'field_distance' => $this->distance($node),
            'field_route_type' => $this->listLabel($node, 'field_route_type'),
            'field_difficulty' => $this->listLabel($node, 'field_difficulty'),
            'field_landscape' => $this->termNames($node, 'field_landscape', $cache),
            'field_footwear' => $this->listLabel($node, 'field_footwear'),
            'field_start_location' => $this->place($node, $cache),
            'field_walked_on' => $this->lastWalked($node),
            'field_route_by' => $this->text($node, 'field_route_by'),
        ]);
    }
    // #endregion

    // #region practical() — the table Praktische info
    // A new row later = a new field, plus its name in this list.
    private const PRACTICAL_FIELDS = [
        'field_access',
        'field_obstacles',
        'field_best_time',
        'field_public_transport',
        'field_parking',
        'field_remarks',
    ];

    /**
     * The filled-in texts of Praktische info, in the order of the page.
     *
     * @return array<int, array{label: string, value: string}>
     */
    private function practical(NodeInterface $node): array
    {
        $values = [];
        foreach (self::PRACTICAL_FIELDS as $field) {
            $values[$field] = $this->text($node, $field);
        }
        return $this->rows($node, $values);
    }
    // #endregion

    // #region rows() — field => value becomes label + value, empty ones left out
    /**
     * @param array<string, string|null> $values
     *
     * @return array<int, array{label: string, value: string}>
     */
    private function rows(NodeInterface $node, array $values): array
    {
        $rows = [];
        foreach ($values as $field => $value) {
            if ($value !== NULL) {
                // The label comes from Manage fields: change it there, not here.
                $rows[] = ['label' => (string) $node->getFieldDefinition($field)->getLabel(), 'value' => $value];
            }
        }
        return $rows;
    }
    // #endregion

    // #region links() — the GPX and PDF downloads and the route on Komoot
    /**
     * @return array<int, array{label: string, url: string, size: string|null, download: bool}>
     */
    private function links(NodeInterface $node, CacheableMetadata $cache): array
    {
        $links = [];
        foreach (['field_gpx', 'field_pdf'] as $field) {
            $file = $node->get($field)->entity;
            if ($file instanceof FileInterface) {
                $cache->addCacheableDependency($file);
                $links[] = [
                    'label' => (string) $node->getFieldDefinition($field)->getLabel(),
                    'url' => $file->createFileUrl(),
                    'size' => $this->fileSize((int) $file->getSize()),
                    'download' => TRUE,
                ];
            }
        }

        $komoot = $node->get('field_komoot')->first();
        if ($komoot instanceof LinkItemInterface && !$komoot->isEmpty()) {
            $links[] = [
                'label' => 'Route op Komoot',
                'url' => $komoot->getUrl()->toString(),
                'size' => NULL,
                'download' => FALSE,
            ];
        }
        return $links;
    }

    // The address of the GPX file for the map; NULL without one. links() already
    // made the page depend on the file.
    private function route(NodeInterface $node): ?string
    {
        $file = $node->get('field_gpx')->entity;
        return $file instanceof FileInterface ? $file->createFileUrl() : NULL;
    }

    // My points for the map, as JSON for the script. The Dutch label comes from
    // RoutePoints::TYPES, so a type is renamed there only.
    private function points(NodeInterface $node): string
    {
        if (!$node->hasField(RoutePoints::FIELD)) {
            return '[]';                             // code before config, during a deploy
        }
        try {
            $points = RoutePoints::parse((string) $node->get(RoutePoints::FIELD)->value);
        }
        catch (\JsonException) {
            return '[]';
        }
        return (string) json_encode(array_map(
            static fn(array $point): array => $point + ['label' => RoutePoints::TYPES[$point['type']]],
            $points,
        ), JSON_UNESCAPED_UNICODE);
    }

    // 84211 → '84 kB'; 2400000 → '2,4 MB'.
    private function fileSize(int $bytes): string
    {
        return $bytes < 1000000
            ? max(1, (int) round($bytes / 1000)) . ' kB'
            : number_format($bytes / 1000000, 1, ',', '.') . ' MB';
    }
    // #endregion

    // #region one fact each: distance, list, terms, place, date, text — NULL when empty
    // '8.5' in the database → '8,5 km'; '12.0' → '12 km'.
    private function distance(NodeInterface $node): ?string
    {
        $value = $this->text($node, 'field_distance');
        if ($value === NULL) {
            return NULL;
        }
        return rtrim(rtrim(number_format((float) $value, 1, ',', ''), '0'), ',') . ' km';
    }

    // The database holds the key ('loop'); visitors see the label ('Rondwandeling').
    private function listLabel(NodeInterface $node, string $field): ?string
    {
        $key = $this->text($node, $field);
        if ($key === NULL) {
            return NULL;
        }
        $labels = $node->getFieldDefinition($field)->getFieldStorageDefinition()->getSetting('allowed_values');
        return isset($labels[$key]) ? (string) $labels[$key] : NULL;
    }

    // Several terms on one line: 'Water, Bos'.
    private function termNames(NodeInterface $node, string $field, CacheableMetadata $cache): ?string
    {
        $names = [];
        foreach ($node->get($field)->referencedEntities() as $term) {
            $cache->addCacheableDependency($term);
            $names[] = $term->label();
        }
        return $names === [] ? NULL : implode(', ', $names);
    }

    // 'Diepenheim, Overijssel': the plaats and the term above it in Regio.
    private function place(NodeInterface $node, CacheableMetadata $cache): ?string
    {
        $town = $node->get('field_start_location')->entity;
        if (!$town instanceof TermInterface) {
            return NULL;
        }
        $cache->addCacheableDependency($town);
        $names = [$town->getName()];

        /** @var \Drupal\taxonomy\TermStorageInterface $terms */
        $terms = $this->entityTypeManager->getStorage('taxonomy_term');
        $parents = $terms->loadParents((int) $town->id());
        $province = reset($parents);                 // FALSE when there is no parent
        if ($province instanceof TermInterface) {
            $cache->addCacheableDependency($province);
            $names[] = $province->getName();
        }
        return implode(', ', $names);
    }

    // Only the newest walk, in whatever order the dates were typed. Stored as
    // '2027-03-12', so the highest text is also the newest date.
    private function lastWalked(NodeInterface $node): ?string
    {
        $dates = array_filter(array_column($node->get('field_walked_on')->getValue(), 'value'));
        return $dates === [] ? NULL : (new \DateTimeImmutable(max($dates)))->format('d-m-Y');
    }

    private function text(NodeInterface $node, string $field): ?string
    {
        $value = trim((string) $node->get($field)->value);
        return $value === '' ? NULL : $value;
    }
    // #endregion

    // #region gallery() — the first photos of the Lightroom collection
    /**
     * NULL without a collection, or when the collection has no photos.
     *
     * @return array{view: array, url: string|null, count: int}|null
     */
    private function gallery(NodeInterface $node, CacheableMetadata $cache): ?array
    {
        $collection = $node->get('field_photo_collection')->entity;
        if (!$collection instanceof TermInterface) {
            return NULL;
        }
        $cache->addCacheableDependency($collection);
        // A photo added or removed by the import changes the number below.
        $cache->addCacheTags(['media_list']);

        $count = (int) $this->entityTypeManager->getStorage('media')->getQuery()
            ->accessCheck(TRUE)
            ->condition('bundle', 'image')
            ->condition('status', 1)
            ->condition('field_collections', $collection->id())
            ->count()
            ->execute();
        if ($count === 0) {
            return NULL;
        }

        return [
            // The gallery of /collectie/<ID> with its lightbox, first 8 only.
            'view' => [
                '#type' => 'view',
                '#name' => 'collection_gallery',
                '#display_id' => 'page_photos',
                '#arguments' => [$collection->id()],
            ],
            // No link when every photo is already on the page.
            'url' => $count > self::PHOTOS_SHOWN
                ? Url::fromRoute('view.collection_gallery.page_1', ['arg_0' => $collection->id()])->toString()
                : NULL,
            'count' => $count,
        ];
    }
    // #endregion

    // #region photo() — the featured image at full width
    /**
     * Address, sizes and alt text of the featured image; NULL without one.
     *
     * @return array{src: string, srcset: string, width: int, height: int, alt: string}|null
     */
    private function photo(NodeInterface $node, CacheableMetadata $cache): ?array
    {
        $media = $node->get('field_featured_image')->entity;
        if (!$media instanceof MediaInterface) {
            return NULL;
        }
        $cache->addCacheableDependency($media);

        $item = $media->get('field_media_image')->first();
        $file = $item?->entity;
        if (!$file instanceof FileInterface || !$media->isPublished() || !$item->width || !$item->height) {
            return NULL;
        }
        $cache->addCacheableDependency($file);

        $copies = [];
        foreach ($this->entityTypeManager->getStorage('image_style')->loadMultiple(self::PHOTO_STYLES) as $style) {
            if (!$style instanceof ImageStyleInterface) {
                continue;
            }
            $cache->addCacheableDependency($style);
            $size = ['width' => (int) $item->width, 'height' => (int) $item->height];
            $style->transformDimensions($size, $file->getFileUri());   // changes $size in place
            // Keyed by width: a small original gives the same width twice.
            $copies[(int) $size['width']] ??= [
                'src' => $style->buildUrl($file->getFileUri()),
                'width' => (int) $size['width'],
                'height' => (int) $size['height'],
            ];
        }
        if ($copies === []) {
            return NULL;
        }
        ksort($copies);                              // smallest first

        // The smallest copy is the plain src, for a browser without srcset.
        return reset($copies) + [
            'srcset' => implode(', ', array_map(
                static fn(array $copy): string => $copy['src'] . ' ' . $copy['width'] . 'w',
                $copies,
            )),
            'alt' => (string) $item->alt,
        ];
    }
    // #endregion
}
