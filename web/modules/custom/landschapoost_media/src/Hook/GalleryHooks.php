<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media\Hook;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\file\FileInterface;
use Drupal\image\ImageStyleInterface;
use Drupal\media\MediaInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\taxonomy\TermInterface;

/**
 * The lightbox on the collection galleries (document 18, 9.4).
 */
final class GalleryHooks
{
    // #region constants and constructor
    // The two image styles the lightbox uses (document 18, 9.4, *Decided after the comparison*).
    private const STYLE = 'lightbox';          // 2048 AVIF — what everyone gets
    private const STYLE_HD = 'lightbox_2560';  // 2560 AVIF — the HD button, desktop only

    // entityTypeManager: to load the image styles (config entities, like media types).
    // entityTypeManager: to load the image styles and the province above a town.
    // dateFormatter: the shot time in the caption (piece 5).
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
        ];
    }
    // #endregion

    // #region preprocessMedia() — the lightbox addresses and sizes for the template
    /**
     * Implements hook_preprocess_media().
     */
    // Runs before every media template is rendered; only acts on Image in the
    // Gallery view mode. Adds two variables the template can print:
    //   lightbox    = ['src' => …, 'width' => …, 'height' => …]   (2048 copy)
    //   lightbox_hd = the same for the 2560 copy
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
        $variables['lightbox_hd'] = $this->copy(self::STYLE_HD, $uri, $width, $height);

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
            // 'Kasteel Warmelo · Diepenheim, Overijssel' — either half may be missing.
            'place'    => self::join([$this->text($media, 'field_sublocation'), $this->place($media)]),
            // Authored on = the shot time (set by the import); same format as the Media list.
            'shot'     => $this->dateFormatter->format($media->getCreatedTime(), 'custom', 'd-m-Y H:i'),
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
