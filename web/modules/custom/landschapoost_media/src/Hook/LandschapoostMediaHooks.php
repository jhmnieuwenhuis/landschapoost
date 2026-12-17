<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media\Hook;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\landschapoost_media\PhotoMetadataReader;

use Drupal\file\FileInterface;
use Drupal\media\MediaInterface;

class LandschapoostMediaHooks
{
    //
    // You find MediaInterface by :
    // look at web/core/modules/media/src/MediaInterface.php
    // for file you would look in web/core/modules/file/src/FileInterface.php
    //

    // Constants and constructor
    // The names this class works with, and the three services Drupal injects
    // (constructor property promotion: each parameter is also a private property).

    private const VOCABULARY = 'region';
    private const FIELD_NAME = 'field_location';
    private const GPS_FIELD = 'field_gps';
    // Photo details: field on Image => key in the reader's result.
    private const DETAIL_FIELDS = [
        'field_title'        => 'title',
        'field_caption'      => 'caption',
        'field_sublocation'  => 'sublocation',
        'field_exposure'     => 'exposure',
        'field_aperture'     => 'aperture',
        'field_iso'          => 'iso',
        'field_focal_length' => 'focal_length',
    ];

    public function __construct(
        private readonly EntityTypeManagerInterface $entityTypeManager,
        private readonly FileSystemInterface $fileSystem,
        private readonly MessengerInterface $messenger,
        private readonly PhotoMetadataReader $metadataReader,   // photo details (part 9, step 3)

    ) {}
    
    // fillLocation() — IPTC province + town → field_location
    // Runs on every save of an Image. Reads province (2#095) and town (2#090)
    // from the IPTC block; Lightroom wins: a different place replaces the
    // current Location, the same place changes nothing.

    /**
     * Implements hook_media_presave().
     *
     * //this hook will only be called when a media entity is saved, not when a file is saved.
     */
    #[Hook('media_presave')]
    public function fillLocation(MediaInterface $media): void
    {
        // Guards: only Image media with a real file on disk
        //is media of type image? if not, return
        if ($media->bundle() !== 'image') {
            return;
        }

        // Get the file entity from the media entity.
        $file = $media->get('field_media_image')->entity;
        if (!$file instanceof FileInterface) {
            $this->messenger->addWarning('Not a file: ' . $media->label());
            return;
        }

        // Get the real path of the file.
        $uri = $file->getFileUri(); // public://afbeeldingen/…
        $path = $this->fileSystem->realpath($uri);
        if ($path === false) {
            $this->messenger->addWarning('Could not resolve file path for ' . $media->label());
            return;
        }

        // Read IPTC: APP13 block → province and town
        // getimagesize() fills $info with the file's APP blocks; IPTC is in APP13.
        // The @ hides PHP warnings for odd files (the checks below handle them).

        // Get the IPTC data from the image file.
        $info = [];
        @getimagesize($path, $info);
        if (!isset($info['APP13'])) {
            $this->messenger->addWarning('No IPTC data found for ' . $media->label());
            return;
        }

        // Parse the IPTC data.
        $iptc = iptcparse($info['APP13']);
        if ($iptc === false) {
            $this->messenger->addWarning('Failed to parse IPTC data for ' . $media->label());
            return;
        }

        // Get the province and town from the IPTC data.
        $province = trim($iptc['2#095'][0] ?? '');
        $town = trim($iptc['2#090'][0] ?? '');

        // Compare with the current Location — stop when nothing changed
        // The field holds the town term; the province is that term's parent.
        // ?-> (nullsafe) gives null instead of an error when the field is empty.

        //self means "this class". You need it because a constant belongs to the class, not to one object made from it.
        $current = $media->get(self::FIELD_NAME)->entity;        // the town term, or null when empty
        $currentTown = $current?->getName();
        $currentProvince = $current?->get('parent')->entity?->getName();

        if ($province === $currentProvince && $town === $currentTown) {
            return;
        }

        // Check if the province or town are empty. If they are, we can't proceed.
        if ($province === '' || $town === '') {
            $this->messenger->addWarning('Location information could not be determined for ' . $media->label());
            return;
        }

        // Set the new Location: province term, town term under it
        // No $media->save() here: presave runs during the save, so setting the
        // field is enough — Drupal stores it right after this hook.

        $this->messenger->addStatus('Location set from: ' . $currentProvince . ':' . $currentTown . ' to: ' . $province . ':' . $town);

        // 1. Find or create the root province term (parent = 0).
        $provinceTid = $this->findOrCreateTerm($province, 0);

        // 2. Find or create the town term under the province.
        $townTid = $this->findOrCreateTerm($town, $provinceTid);

        // 3. Assign the town term to the media entity's field_location.
        $media->set(self::FIELD_NAME, ['target_id' => $townTid]);
    }

    // findOrCreateTerm() — look up a Regio term by name + parent, create it when missing
    // Name AND parent together, so Hengelo (Overijssel) and Hengelo (Gelderland)
    // stay two separate terms. Returns the term ID.

    private function findOrCreateTerm(string $name, int $parentId): int
    {
        //$this->entityTypeManager is the service you injected in the constructor.
        //It knows every entity type on the site, the list you put in section 1 of your 16n note: media, file, taxonomy_term, node and so on.

        //getStorage('taxonomy_term') asks it for the storage handler of one entity type, by its machine name.
        // can be any entity type, not just taxonomy_term like node or media.
        //For terms you get a TermStorage object. For 'media' you'd get the media storage, for 'file' the file storage.

        //$storage keeps it in a variable, because the method uses it twice: once to search, once to create.
        $storage = $this->entityTypeManager->getStorage('taxonomy_term');

        // Look it up
        // Check if a term with this exact name and parent already exists in the vocabulary.
        // searches for terms with these values, returns an array keyed by ID
        $existing = $storage->loadByProperties([
            'vid' => self::VOCABULARY,
            'name' => $name,
            'parent' => $parentId,
        ]);

        // If it exists, return its ID.
        if (!empty($existing)) {
            $term = reset($existing);
            return (int) $term->id();
        }

        // Create it
        // Create and save the new term if it does not exist.
        $term = $storage->create([
            'vid' => self::VOCABULARY,
            'name' => $name,
            'parent' => [$parentId],
        ]);
        $term->save();
        $this->messenger->addStatus('New term created: ' . $term->label() . ' with ID: ' . $term->id());

        return (int) $term->id();
    }
    
    // fillGps() — EXIF GPS → field_gps
    // A second presave hook on the same event: GPS is EXIF, not IPTC, so it must
    // also work for a file without an IPTC block (fillLocation() stops early there).
    // Lightroom wins: no GPS in the file empties the field (privacy).

    /**
     * Fills field_gps from the EXIF GPS data in the image file.
     *
     * GPS lives in EXIF, not IPTC, so this does not depend on the IPTC block.
     */
    #[Hook('media_presave')]
    public function fillGps(MediaInterface $media): void
    {
        // Guards: Image with field_gps and a real file
        if ($media->bundle() !== 'image' || !$media->hasField(self::GPS_FIELD)) {
            return;
        }

        $file = $media->get('field_media_image')->entity;
        if (!$file instanceof FileInterface) {
            return;
        }

        $path = $this->fileSystem->realpath($file->getFileUri());
        if ($path === false) {
            return; // fillLocation() already warns about this
        }

        // Read EXIF GPS — none in the file: empty the field
        // 'GPS' = only read when the file has a GPS section; true = return it as
        // sub-arrays per section, so the values are under $exif['GPS'][...].
        $exif = @exif_read_data($path, 'GPS', true);
        if (empty($exif['GPS']['GPSLatitude']) || empty($exif['GPS']['GPSLongitude'])) {
            // No GPS in the file: Lightroom wins, so remove any old coordinates.
            if (!$media->get(self::GPS_FIELD)->isEmpty()) {
                $media->set(self::GPS_FIELD, NULL);
                $this->messenger->addStatus('GPS removed for ' . $media->label());
            }
            return;
        }

        // Convert to decimal degrees
        $lat = $this->gpsToDecimal($exif['GPS']['GPSLatitude'], $exif['GPS']['GPSLatitudeRef'] ?? 'N');
        $lon = $this->gpsToDecimal($exif['GPS']['GPSLongitude'], $exif['GPS']['GPSLongitudeRef'] ?? 'E');

        // Unchanged? Stop — otherwise store as WKT POINT
        // Floats are compared with a tolerance, never with ===: tiny rounding
        // differences would otherwise count as a change on every save.

        // Only touch the field if the coordinates actually moved (~1 cm tolerance).
        $item = $media->get(self::GPS_FIELD)->first();
        if ($item && abs((float) $item->lat - $lat) < 1e-7 && abs((float) $item->lon - $lon) < 1e-7) {
            return;
        }

        // WKT: longitude first.
        // %F always writes a dot as decimal separator, whatever the locale.
        $media->set(self::GPS_FIELD, sprintf('POINT(%.7F %.7F)', $lon, $lat));
    }
    
    // gpsToDecimal() — EXIF degrees/minutes/seconds → one decimal number
    // EXIF stores each part as a fraction string, e.g. ['52/1', '21/1', '3012/100'].
    // Result: degrees + minutes / 60 + seconds / 3600; South and West are negative.

    /**
     * Converts an EXIF degrees/minutes/seconds array to decimal degrees.
     */
    private function gpsToDecimal(array $coord, string $ref): float
    {
        // Each 'a/b' → a / b; a plain number stays as it is; b = 0 never divides.
        $parts = array_map(static function ($val): float {
            $f = explode('/', (string) $val);
            return count($f) === 2 && (float) $f[1] != 0.0
                ? (float) $f[0] / (float) $f[1]
                : (float) $val;
        }, $coord);

        $decimal = ($parts[0] ?? 0) + ($parts[1] ?? 0) / 60 + ($parts[2] ?? 0) / 3600;

        return in_array($ref, ['S', 'W'], true) ? -$decimal : $decimal;
    }
        // fillDetails() — title, caption, sublocation and shooting data → seven fields
    // Runs on every save of an Image, like fillLocation() and fillGps().
    // Lightroom wins: a value in the file is set or updated, no value empties the field.

    /**
     * Fills the photo-detail fields from the file (document 18, part 9, step 3).
     */
    #[Hook('media_presave')]
    public function fillDetails(MediaInterface $media): void
    {
        // Guards: only Image media with a real file on disk (same as fillGps()).
        if ($media->bundle() !== 'image') {
            return;
        }
        $file = $media->get('field_media_image')->entity;
        if (!$file instanceof FileInterface) {
            return;
        }
        $path = $this->fileSystem->realpath($file->getFileUri());
        if ($path === false) {
            return; // fillLocation() already warns about this
        }

        // Read the file once; every value is NULL when it isn't in the file.
        $values = $this->metadataReader->read($path);

        foreach (self::DETAIL_FIELDS as $field => $key) {
            // Code deployed before its config? Then the field doesn't exist yet: skip.
            if (!$media->hasField($field)) {
                continue;
            }
            // Only touch a field whose value really changes.
            if ($this->sameValue($media->get($field)->value, $values[$key])) {
                continue;
            }
            // NULL empties the field — Lightroom wins, as with GPS.
            $media->set($field, $values[$key]);
        }
    }

    /**
     * TRUE when the stored value and the value from the file are the same.
     *
     * The database gives text ('8.0', '800'); the reader gives numbers (8.0, 800).
     * So numbers are compared as numbers, with a small tolerance, never with ===.
     */
    private function sameValue(mixed $current, mixed $new): bool
    {
        if ($current === null || $current === '') {
            return $new === null;              // both empty → same
        }
        if ($new === null) {
            return false;                      // stored, but gone from the file
        }
        if (is_int($new) || is_float($new)) {
            return is_numeric($current) && abs((float) $current - (float) $new) < 0.001;
        }
        return (string) $current === (string) $new;
    }
}
