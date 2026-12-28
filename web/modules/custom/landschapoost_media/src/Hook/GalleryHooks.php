<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media\Hook;

use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\file\FileInterface;
use Drupal\image\ImageStyleInterface;
use Drupal\landschapoost_media\SunTime;
use Drupal\media\MediaInterface;
use Drupal\taxonomy\TermInterface;

/**
 * The lightbox on the collection galleries (document 18, 9.4).
 */
final class GalleryHooks
{
    // #region constants and constructor
    // The lightbox copies (document 18, 9.4, *Decided after the comparison*).
    // STYLE is PhotoSwipe's plain src (what a browser without srcset gets) and
    // its layout size: zooming in shows the photo at this copy's width. The
    // largest copy, so on any screen zooming in reaches the 2560 copy (step 5).
    private const STYLE = 'lightbox_2560';       // 2560 AVIF
    // The srcset: the browser picks the smallest copy that is sharp enough for
    // the space the photo gets, also when zooming (decided 22 December 2026,
    // instead of the HD button).
    private const SRCSET_STYLES = [
        'lightbox_1280',                         // 1280 AVIF — phones, small windows
        'lightbox',                              // 2048 AVIF — laptops, tablets
        'lightbox_2560',                         // 2560 AVIF — big and retina screens, zooming
    ];

    // entityTypeManager: to load the image styles and the province term.
    // dateFormatter: the shot time in the caption.
    public function __construct(
        private readonly EntityTypeManagerInterface $entityTypeManager,
        private readonly DateFormatterInterface $dateFormatter,
    ) {}
    // #endregion

    // #region theme() — tell Drupal this module has a template for Image in the Gallery view mode
    /**
     * Implements hook_theme().
     */
    // Media already suggests the name media__image__gallery (bundle + view mode),
    // but Drupal only looks for its template in themes. Registering it here with
    // 'base hook' => 'media' makes Drupal look in this module's templates/ folder
    // too: templates/media--image--gallery.html.twig (underscores become dashes).
    #[Hook('theme')]
    public function theme(): array
    {
        return [
            'media__image__gallery' => ['base hook' => 'media'],
            // Photo tiles for the subject pages (document 18, 9.5):
            // templates/landschapoost-tiles.html.twig.
            'landschapoost_tiles' => [
                'variables' => ['tiles' => [], 'heading' => NULL],
            ],
        ];
    }
    // #endregion

    // #region preprocessMedia() — the lightbox data for the template
    /**
     * Implements hook_preprocess_media().
     */
    // Runs before every media template is rendered; only acts on Image in the
    // Gallery view mode. Adds three variables the template can print:
    //   lightbox        = ['src' => …, 'width' => …, 'height' => …]   (2048 copy)
    //   lightbox_srcset = '…1280w, …2048w, …2560w', or NULL
    //   caption         = the lines under the photo (piece 5, part 1)
    #[Hook('preprocess_media')]
    public function preprocessMedia(array &$variables): void
    {
        // Guards: only an Image media item, only in the Gallery view mode.
        $media = $variables['elements']['#media'] ?? NULL;
        if (
            !$media instanceof MediaInterface
            || $media->bundle() !== 'image'
            || ($variables['elements']['#view_mode'] ?? '') !== 'gallery'
        ) {
            return;
        }

        // The image field's first item knows the original's width and height
        // (Drupal stores them on upload/import); its ->entity is the File.
        $item = $media->get('field_media_image')->first();
        $file = $item?->entity;
        if (!$file instanceof FileInterface) {
            return;
        }

        $uri = $file->getFileUri();                 // public://afbeeldingen/2026-12/….jpg
        $width = (int) $item->width;
        $height = (int) $item->height;

        $variables['lightbox'] = $this->copy(self::STYLE, $uri, $width, $height);
        // Piece 5, part 4: all copies, the browser picks (decided 22 December 2026).
        $variables['lightbox_srcset'] = $this->srcset($uri, $width, $height);

        // Piece 5: the caption the lightbox will show (document 18, 9.4).
        $variables['caption'] = $this->caption($media);
    }
    // #endregion

    // #region copy() — address and size of one image-style copy
    /**
     * Address, width and height of the copy an image style makes of $uri.
     *
     * NULL when the style doesn't exist or the original's size is unknown.
     */
    // PhotoSwipe must know a photo's size BEFORE it loads it (to animate and
    // lay out). transformDimensions() works it out from the original's size and
    // the style's effects (Scale 2048 × 2048: a 2560 × 1707 original → 2048 × 1366)
    // without making the copy. buildUrl() gives the copy's address; the copy
    // itself is made on its first request, as for every image style.
    private function copy(string $styleId, string $uri, int $width, int $height): ?array
    {
        $style = $this->entityTypeManager->getStorage('image_style')->load($styleId);
        if (!$style instanceof ImageStyleInterface || $width === 0 || $height === 0) {
            return NULL;
        }

        $dimensions = ['width' => $width, 'height' => $height];
        $style->transformDimensions($dimensions, $uri);   // changes $dimensions in place

        return [
            'src' => $style->buildUrl($uri),
            'width' => (int) $dimensions['width'],
            'height' => (int) $dimensions['height'],
        ];
    }
    // #endregion

    // #region srcset() — all lightbox copies in one srcset string
    /**
     * The srcset for PhotoSwipe: '<url> 1280w, <url> 2048w, <url> 2560w'.
     *
     * NULL when fewer than two different sizes exist: then the plain src is enough.
     */
    // The number before the w is the copy's real width, worked out by copy()
    // with transformDimensions(): a portrait photo's 1280 copy is 853 wide, so
    // it says 853w. Keyed by width, because a small original gives the same
    // width for several styles (upscaling is off): a 1600 px original makes a
    // 1280 copy and two 1600 copies, and a srcset may list each width only once.
    private function srcset(string $uri, int $width, int $height): ?string
    {
        $candidates = [];
        foreach (self::SRCSET_STYLES as $styleId) {
            $copy = $this->copy($styleId, $uri, $width, $height);
            if ($copy === NULL) {
                continue;                        // style missing: leave it out
            }
            // The first style with this width wins: the smaller style (1280
            // before 2048), so the same pixels are never made twice.
            $candidates[$copy['width']] ??= $copy['src'] . ' ' . $copy['width'] . 'w';
        }

        if (count($candidates) < 2) {
            return NULL;
        }
        ksort($candidates);                      // smallest first — easier to read
        return implode(', ', $candidates);
    }
    // #endregion

    // #region caption() — the lines under the photo in the lightbox
    /**
     * The caption parts of one photo as plain strings; NULL for an empty part.
     *
     * @return array{title: ?string, subtitle: ?string, place: ?string, shot: string, details: ?string}
     */
    // Design: document 18, 9.3, *What shows where*. Only plain strings: Twig
    // escapes them, so text from Lightroom can never put HTML into the page.
    private function caption(MediaInterface $media): array
    {
        $exposure = $this->text($media, 'field_exposure');      // '1/500' or '2'
        $aperture = $this->text($media, 'field_aperture');      // '8.0', '5.6'
        $iso      = $this->text($media, 'field_iso');           // '800'
        $focal    = $this->text($media, 'field_focal_length');  // '200'

        return [
            'title'    => $this->text($media, 'field_title'),
            'subtitle' => $this->text($media, 'field_caption'),
            // 'Diepenheim, Overijssel'. Nabij (field_sublocation) is left out on
            // purpose: the nearest road says too precisely where a photo was taken
            // (privacy, decided 25 December 2026).
            'place'    => $this->place($media),
            // Authored on = the shot time (set by the import); same format as the Media list.
            // Then the sun: '20-05-2025 05:48 · 20 min na zonsopkomst'.
            'shot'     => self::join([
                $this->dateFormatter->format($media->getCreatedTime(), 'custom', 'd-m-Y H:i'),
                $this->sun($media),
            ]),
            // '1/500 s · f/8 · ISO 800 · 200 mm' — only the values the photo has.
            'details'  => self::join([
                $exposure !== NULL ? $exposure . ' s' : NULL,
                $aperture !== NULL ? 'f/' . (float) $aperture : NULL,  // (float) '8.0' prints as 8
                $iso !== NULL ? 'ISO ' . $iso : NULL,
                $focal !== NULL ? $focal . ' mm' : NULL,
            ]),
        ];
    }
    // #endregion

    // #region sun() — '20 min na zonsopkomst'
    // Calculated from the shot time and the photo's GPS. Without GPS (removed
    // for privacy) the centre of the plaats is close enough: across a village
    // the sun rises within the same few seconds. Neither: no text.
    private function sun(MediaInterface $media): ?string
    {
        $spot = $media->hasField('field_gps') ? $media->get('field_gps')->first() : NULL;
        if ($spot === NULL) {
            $town = $media->hasField('field_location') ? $media->get('field_location')->entity : NULL;
            $spot = $town instanceof TermInterface && $town->hasField('field_centroid')
                ? $town->get('field_centroid')->first()
                : NULL;
        }
        return $spot === NULL
            ? NULL
            : SunTime::describe((int) $media->getCreatedTime(), (float) $spot->lat, (float) $spot->lon);
    }
    // #endregion

    // #region text() — one field's value as a trimmed string, or NULL
    private function text(MediaInterface $media, string $field): ?string
    {
        if (!$media->hasField($field) || $media->get($field)->isEmpty()) {
            return NULL;
        }
        $value = trim((string) $media->get($field)->value);
        return $value === '' ? NULL : $value;
    }
    // #endregion

    // #region place() — 'town, province' from field_location
    // field_location points to the town (fillLocation() puts it under its
    // province in Regio), so the province is the town's parent term.
    private function place(MediaInterface $media): ?string
    {
        $town = $media->hasField('field_location') ? $media->get('field_location')->entity : NULL;
        if (!$town instanceof TermInterface) {
            return NULL;
        }

        /** @var \Drupal\taxonomy\TermStorageInterface $terms */
        $terms = $this->entityTypeManager->getStorage('taxonomy_term');
        $parents = $terms->loadParents((int) $town->id());
        $province = reset($parents);                 // FALSE when there is no parent

        return self::join([
            $town->getName(),
            $province instanceof TermInterface ? $province->getName() : NULL,
        ], ', ');
    }
    // #endregion

    // #region join() — glue the non-empty parts together
    // ['1/500 s', NULL, 'ISO 800'] → '1/500 s · ISO 800';  all empty → NULL
    private static function join(array $parts, string $separator = ' · '): ?string
    {
        $parts = array_filter($parts, static fn(?string $part): bool => $part !== NULL && $part !== '');
        return $parts === [] ? NULL : implode($separator, $parts);
    }
    // #endregion
}
