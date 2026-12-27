<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media;

use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\Unicode;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\file\FileInterface;
use Drupal\image\ImageStyleInterface;
use Drupal\media\MediaInterface;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\TermInterface;

/**
 * The fields of a hike or information post as plain values for a template
 * (document 18, part 11, pieces 4 and 5).
 *
 * Shared by the page (PageHooks) and the card in the overview (CardHooks), so
 * '8,5 km' and 'Diepenheim, Overijssel' look the same in both.
 */
final class ContentValues
{
    public function __construct(
        private readonly EntityTypeManagerInterface $entityTypeManager,
    ) {}

    // #region one fact each: distance, list, terms, place, date, text — NULL when empty
    // '8.5' in the database → '8,5 km'; '12.0' → '12 km'.
    public function distance(NodeInterface $node): ?string
    {
        $value = $this->text($node, 'field_distance');
        if ($value === NULL) {
            return NULL;
        }
        return rtrim(rtrim(number_format((float) $value, 1, ',', ''), '0'), ',') . ' km';
    }

    // The database holds the key ('loop'); visitors see the label ('Rondwandeling').
    public function listLabel(NodeInterface $node, string $field): ?string
    {
        $key = $this->text($node, $field);
        if ($key === NULL) {
            return NULL;
        }
        $labels = $node->getFieldDefinition($field)->getFieldStorageDefinition()->getSetting('allowed_values');
        return isset($labels[$key]) ? (string) $labels[$key] : NULL;
    }

    // Several terms on one line: 'Water, Bos'.
    public function termNames(NodeInterface $node, string $field, CacheableMetadata $cache): ?string
    {
        $names = [];
        foreach ($node->get($field)->referencedEntities() as $term) {
            $cache->addCacheableDependency($term);
            $names[] = $term->label();
        }
        return $names === [] ? NULL : implode(', ', $names);
    }

    // 'Diepenheim, Overijssel': the plaats and the term above it in Regio.
    // A hike has it in Startplaats, an information post in Plaats.
    public function place(NodeInterface $node, CacheableMetadata $cache): ?string
    {
        $field = $node->bundle() === 'information' ? 'field_place' : 'field_start_location';
        $town = $node->get($field)->entity;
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
    public function lastWalked(NodeInterface $node): ?string
    {
        $dates = array_filter(array_column($node->get('field_walked_on')->getValue(), 'value'));
        return $dates === [] ? NULL : (new \DateTimeImmutable(max($dates)))->format('d-m-Y');
    }

    public function text(NodeInterface $node, string $field): ?string
    {
        $value = trim((string) $node->get($field)->value);
        return $value === '' ? NULL : $value;
    }
    // #endregion

    // #region summary() — the short text on a card
    // The summary typed with the text; without one the start of the text itself.
    // The card shows three lines at most (css/cards.css).
    public function summary(NodeInterface $node): ?string
    {
        $body = $node->get('body')->first();
        if ($body === NULL) {
            return NULL;
        }
        $text = trim((string) $body->summary) !== '' ? $body->summary : $body->value;
        // A space for each tag, or two paragraphs would be glued together.
        $plain = Html::decodeEntities(strip_tags(str_replace('<', ' <', (string) $text)));
        $plain = trim((string) preg_replace('/\s+/u', ' ', $plain));
        return $plain === '' ? NULL : Unicode::truncate($plain, 200, TRUE, TRUE);
    }
    // #endregion

    // #region photo() — the featured image in several sizes
    /**
     * Address, sizes and alt text of the featured image; NULL without one.
     *
     * @param string[] $styles  image styles; the browser picks one of the copies
     *
     * @return array{src: string, srcset: string, width: int, height: int, alt: string}|null
     */
    public function photo(NodeInterface $node, CacheableMetadata $cache, array $styles): ?array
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
        foreach ($this->entityTypeManager->getStorage('image_style')->loadMultiple($styles) as $style) {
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
