<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media\Hook;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Url;
use Drupal\file\FileInterface;
use Drupal\landschapoost_media\ContentValues;
use Drupal\landschapoost_media\RelatedContent;
use Drupal\landschapoost_media\RoutePoints;
use Drupal\link\LinkItemInterface;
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
        private readonly ContentValues $values,
        private readonly RelatedContent $related,
    ) {}
    // #endregion

    // #region theme() — one template for both content types
    /**
     * Implements hook_theme().
     */
    // Drupal suggests node__hike__full by itself (content type + view mode).
    // Both names point to the same file; a part a content type doesn't have
    // (the route of an information post) is simply empty.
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
    //   references = Bronnen: per line its parts, [[['text' => 'Zie ', 'url' => NULL], ['text' => 'https://…', 'url' => 'https://…']], …]
    //   sources   = Externe links: [['label' => 'Kasteel Warmelo', 'url' => 'https://…'], …]
    //   related   = the lists that lead to other pages (RelatedContent)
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
        $isHike = $node->bundle() === 'hike';   // an information post has no route and no Praktische info

        $variables['page'] = [
            'created' => $this->dateFormatter->format((int) $node->getCreatedTime(), 'custom', 'j F Y'),
            'changed' => $this->dateFormatter->format((int) $node->getChangedTime(), 'custom', 'j F Y'),
            'photo' => $this->values->photo($node, $cache, self::PHOTO_STYLES),
            'facts' => $isHike ? $this->facts($node, $cache) : $this->informationFacts($node, $cache),
            'gallery' => $this->gallery($node, $cache),
            'practical' => $isHike ? $this->practical($node) : [],
            'links' => $isHike ? $this->links($node, $cache) : [],
            'route' => $isHike ? $this->route($node) : NULL,
            'points' => $isHike ? $this->points($node) : '[]',
            'references' => $this->references($node),
            'sources' => $this->sources($node),
            'related' => $this->related->lists($node, $cache),
        ];

        $cache->applyTo($variables);
    }
    // #endregion

    // #region facts() — the box next to the text
    /**
     * The filled-in facts of a hike, in the order of the page.
     *
     * @return array<int, array{label: string, value: string, url: string|null}>
     */
    private function facts(NodeInterface $node, CacheableMetadata $cache): array
    {
        // Startplaats leads to the other hikes from there: the filter of /wandelingen.
        $place = $node->get('field_start_location')->target_id;
        $urls = [
            'field_start_location' => $place
                ? Url::fromUserInput('/wandelingen', ['query' => ['plaats' => $place]])->toString()
                : NULL,
        ];

        return $this->rows($node, [
            'field_distance' => $this->values->distance($node),
            'field_route_type' => $this->values->listLabel($node, 'field_route_type'),
            'field_difficulty' => $this->values->listLabel($node, 'field_difficulty'),
            'field_landscape' => $this->values->termNames($node, 'field_landscape', $cache),
            'field_footwear' => $this->values->listLabel($node, 'field_footwear'),
            'field_start_location' => $this->values->place($node, $cache),
            'field_walked_on' => $this->values->lastWalked($node),
            'field_route_by' => $this->values->text($node, 'field_route_by'),
        ], $urls);
    }
    // #endregion

    // #region informationFacts() — the same box on an information post
    // Both values lead to the filtered overview /informatie.
    /**
     * @return array<int, array{label: string, value: string, url: string|null}>
     */
    private function informationFacts(NodeInterface $node, CacheableMetadata $cache): array
    {
        $urls = [];
        foreach (['field_info_subject' => 'onderwerp', 'field_place' => 'plaats'] as $field => $filter) {
            $term = $node->get($field)->target_id;
            $urls[$field] = $term
                ? Url::fromUserInput('/informatie', ['query' => [$filter => $term]])->toString()
                : NULL;
        }
        return $this->rows($node, [
            'field_info_subject' => $this->values->termNames($node, 'field_info_subject', $cache),
            'field_place' => $this->values->place($node, $cache),
        ], $urls);
    }
    // #endregion

    // #region references() — Bronnen, one line per source
    // Plain text, as typed. A web address in it becomes a link: the line is cut
    // into parts, and the template prints each part as text or as a link.
    /**
     * @return array<int, array<int, array{text: string, url: string|null}>>
     */
    private function references(NodeInterface $node): array
    {
        if (!$node->hasField('field_references')) {
            return [];                               // code before config, during a deploy
        }
        $lines = [];
        foreach ($node->get('field_references') as $item) {
            $line = trim((string) $item->value);
            if ($line === '') {
                continue;
            }
            // The brackets keep the addresses themselves in the result. A full
            // stop, comma or bracket right after an address isn't part of it.
            $parts = preg_split('~(https?://[^\s<>"]*[^\s<>".,;:!?)\]])~i', $line, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
            $lines[] = array_map(static fn(string $part): array => [
                'text' => $part,
                'url' => preg_match('~^https?://~i', $part) ? $part : NULL,
            ], $parts ?: [$line]);
        }
        return $lines;
    }
    // #endregion

    // #region sources() — Externe links (field_sources, once called Bronnen en links)
    // Without a link text the name of the website is shown: 'kasteelwarmelo.nl'.
    /**
     * @return array<int, array{label: string, url: string}>
     */
    private function sources(NodeInterface $node): array
    {
        if (!$node->hasField('field_sources')) {
            return [];                               // code before config, during a deploy
        }
        $sources = [];
        foreach ($node->get('field_sources') as $item) {
            if ($item instanceof LinkItemInterface && !$item->isEmpty()) {
                $url = $item->getUrl()->toString();
                $site = (string) preg_replace('/^www\./', '', (string) parse_url($url, PHP_URL_HOST));
                $sources[] = ['label' => trim((string) $item->title) ?: ($site ?: $url), 'url' => $url];
            }
        }
        return $sources;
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
            $values[$field] = $this->values->text($node, $field);
        }
        return $this->rows($node, $values);
    }
    // #endregion

    // #region rows() — field => value becomes label + value, empty ones left out
    /**
     * @param array<string, string|null> $values
     * @param array<string, string|null> $urls  field => address, for a value that is a link
     *
     * @return array<int, array{label: string, value: string, url: string|null}>
     */
    private function rows(NodeInterface $node, array $values, array $urls = []): array
    {
        $rows = [];
        foreach ($values as $field => $value) {
            if ($value !== NULL) {
                // The label comes from Manage fields: change it there, not here.
                $rows[] = [
                    'label' => (string) $node->getFieldDefinition($field)->getLabel(),
                    'value' => $value,
                    'url' => $urls[$field] ?? NULL,
                ];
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
                    'url' => $this->fileUrl($file),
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
        return $file instanceof FileInterface ? $this->fileUrl($file) : NULL;
    }

    // ?v=… changes with the file: a browser never shows an old copy from its cache.
    private function fileUrl(FileInterface $file): string
    {
        return $file->createFileUrl() . '?v=' . $file->getChangedTime();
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
}
