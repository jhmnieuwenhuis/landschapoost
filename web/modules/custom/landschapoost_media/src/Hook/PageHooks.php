<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media\Hook;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\file\FileInterface;
use Drupal\image\ImageStyleInterface;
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
    //   facts   = [['label' => 'Afstand', 'value' => '8,5 km'], …]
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

        $variables['page'] = [
            'created' => $this->dateFormatter->format((int) $node->getCreatedTime(), 'custom', 'j F Y'),
            'changed' => $this->dateFormatter->format((int) $node->getChangedTime(), 'custom', 'j F Y'),
            'photo' => $this->photo($node, $cache),
            'facts' => $node->bundle() === 'hike' ? $this->facts($node, $cache) : [],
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
        $values = [
            'field_distance' => $this->distance($node),
            'field_route_type' => $this->listLabel($node, 'field_route_type'),
            'field_difficulty' => $this->listLabel($node, 'field_difficulty'),
            'field_landscape' => $this->termNames($node, 'field_landscape', $cache),
            'field_footwear' => $this->listLabel($node, 'field_footwear'),
            'field_start_location' => $this->place($node, $cache),
            'field_walked_on' => $this->lastWalked($node),
            'field_route_by' => $this->text($node, 'field_route_by'),
        ];

        $facts = [];
        foreach ($values as $field => $value) {
            if ($value !== NULL) {
                // The label comes from Manage fields: change it there, not here.
                $facts[] = ['label' => (string) $node->getFieldDefinition($field)->getLabel(), 'value' => $value];
            }
        }
        return $facts;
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
