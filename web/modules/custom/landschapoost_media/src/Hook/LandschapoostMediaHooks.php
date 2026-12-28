<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media\Hook;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\landschapoost_media\KadasterPlaceFinder;
use Drupal\landschapoost_media\PhotoMetadataReader;
use Drupal\landschapoost_media\PlaceCentres;
use Drupal\taxonomy\TermInterface;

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
    // The names this class works with, and the services Drupal injects
    // (constructor property promotion: each parameter is also a private property).

    private const VOCABULARY = 'region';
    private const FIELD_NAME = 'field_location';
    private const GPS_FIELD = 'field_gps';
    // The gemeente: its own list and field; and where the place came from.
    private const MUNICIPALITY_VOCABULARY = 'municipality';
    private const MUNICIPALITY_FIELD = 'field_municipality';
    private const SOURCE_FIELD = 'field_location_source';
    private const KADASTER = 'kadaster';
    private const LIGHTROOM = 'lightroom';
    private const NONE = 'none';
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
        private readonly KadasterPlaceFinder $placeFinder,      // plaats and gemeente from GPS (part 9, step 7)
        private readonly PlaceCentres $placeCentres,            // the plaats's centre for the map (part 10)
    ) {}
    
    // #region fillLocation() — the place: Kadaster first, then Lightroom, otherwise none
    // Runs on every save of an Image and fills three fields:
    //   field_location         the plaats, a Regio term under its province
    //   field_municipality     the gemeente (only known from the Kadaster)
    //   field_location_source  kadaster, lightroom or none; empty = not looked up yet
    // Lightroom stays in charge: the GPS and City both come from the file.

    /**
     * Implements hook_media_presave().
     */
    #[Hook('media_presave')]
    public function fillLocation(MediaInterface $media): void
    {
        // #region Guards: only Image media with a real file on disk
        if ($media->bundle() !== 'image') {
            return;
        }
        $file = $media->get('field_media_image')->entity;
        if (!$file instanceof FileInterface) {
            $this->messenger->addWarning('Not a file: ' . $media->label());
            return;
        }
        $path = $this->fileSystem->realpath($file->getFileUri());   // public://afbeeldingen/… → the path on disk
        if ($path === false) {
            $this->messenger->addWarning('Could not resolve file path for ' . $media->label());
            return;
        }
        // Code deployed before its config? Then the new fields don't exist yet: skip.
        if (!$media->hasField(self::MUNICIPALITY_FIELD) || !$media->hasField(self::SOURCE_FIELD)) {
            return;
        }
        // #endregion

        // #region 1. The Kadaster, when the file has GPS
        $gps = $this->readGps($path);
        if ($gps !== null) {
            // Looked up before, and the photo is still at the same spot: done.
            // This keeps an ordinary save from asking the Kadaster again.
            $fromKadaster = $media->get(self::SOURCE_FIELD)->value === self::KADASTER;
            if (
                $fromKadaster && !$media->get(self::FIELD_NAME)->isEmpty()
                && !$this->hasMoved($media, $gps) && !$this->placeEdited($media)
            ) {
                return;
            }

            try {
                $found = $this->placeFinder->find($gps['lat'], $gps['lon']);
            } catch (\RuntimeException $e) {
                $this->messenger->addWarning($media->label() . ': ' . $e->getMessage());
                // A photo that has a place keeps it. The empty source says "not
                // looked up yet", so the next save tries again.
                if (!$media->get(self::FIELD_NAME)->isEmpty()) {
                    $media->set(self::SOURCE_FIELD, null);
                    return;
                }
                $found = null;   // a new photo: use Lightroom's City for now
            }

            if ($found !== null) {
                $this->setPlace($media, $found['province'], $found['place'], $found['municipality'], self::KADASTER);
                return;
            }
        }
        // #endregion

        // #region 2. Lightroom's City: no GPS, outside the Netherlands, or no answer
        [$province, $city] = $this->readCity($path);
        if ($province !== '' && $city !== '') {
            $this->setPlace($media, $province, $city, null, self::LIGHTROOM);
            return;
        }
        // #endregion

        // #region 3. Neither: no place
        // Also empties an older place: GPS taken out of the file for privacy must
        // not leave the plaats behind that was looked up with it.
        $this->messenger->addWarning('No place found for ' . $media->label());
        $media->set(self::FIELD_NAME, null);
        $media->set(self::MUNICIPALITY_FIELD, null);
        $media->set(self::SOURCE_FIELD, self::NONE);
        // #endregion
    }
    // #endregion

    // #region setPlace() — store plaats, gemeente and source on the photo
    // No $media->save() here: presave runs during the save, so setting the
    // fields is enough — Drupal stores them right after this hook.
    private function setPlace(MediaInterface $media, string $province, string $place, ?string $municipality, string $source): void
    {
        // The field holds the plaats term; the province is that term's parent.
        // ?-> (nullsafe) gives null instead of an error when the field is empty.
        $current = $media->get(self::FIELD_NAME)->entity;
        $old = $current ? $current->getName() . ', ' . $current->get('parent')->entity?->getName() : '(none)';
        $new = $place . ', ' . $province;

        if ($old !== $new) {
            // The province at the top (parent 0), the plaats under it.
            $provinceId = $this->findOrCreateTerm($province, 0);
            $media->set(self::FIELD_NAME, ['target_id' => $this->findOrCreateTerm($place, $provinceId)]);
            $this->messenger->addStatus($media->label() . ': ' . $old . ' → ' . $new . ' (' . $source . ')');
        }

        // The gemeente has its own list, without levels. Lightroom doesn't tell
        // whether City is a gemeente or a plaats, so then the field stays empty.
        $media->set(self::MUNICIPALITY_FIELD, $municipality === null
            ? null
            : ['target_id' => $this->findOrCreateTerm($municipality, 0, self::MUNICIPALITY_VOCABULARY)]);
        $media->set(self::SOURCE_FIELD, $source);

        // #region The plaats's centre for the map (document 18, part 10)
        // Looked up once: the first time a photo gets a plaats that has no centre
        // yet. After that fill() answers PRESENT without asking the Kadaster.
        $term = $media->get(self::FIELD_NAME)->entity;
        if ($term instanceof TermInterface) {
            try {
                if ($this->placeCentres->fill($term, $municipality) === PlaceCentres::FILLED) {
                    $this->messenger->addStatus('Centre stored for ' . $term->getName());
                }
            } catch (\RuntimeException $e) {
                // Not a reason to stop the save: the photo is fine, only the map
                // waits. `drush landschapoost:centres` fills it later.
                $this->messenger->addWarning('No centre for ' . $term->getName() . ' yet: ' . $e->getMessage());
            }
        }
        // #endregion
    }
    // #endregion

    // #region readCity() — Lightroom's province and City from the IPTC block
    // Returns [province, city]; an empty text when it isn't in the file.
    private function readCity(string $path): array
    {
        // getimagesize() fills $info with the file's APP blocks; IPTC is in APP13.
        // The @ hides PHP warnings for odd files.
        $info = [];
        @getimagesize($path, $info);
        $iptc = isset($info['APP13']) ? (iptcparse($info['APP13']) ?: []) : [];

        // 2#095 = Province-State, 2#090 = City.
        return [trim($iptc['2#095'][0] ?? ''), trim($iptc['2#090'][0] ?? '')];
    }
    // #endregion

    // #region hasMoved() — is the GPS in the file different from the last save?
    // getOriginal() = the photo as it is in the database now. Comparing with
    // that, not with $media, works whichever hook runs first.
    private function hasMoved(MediaInterface $media, array $gps): bool
    {
        $before = $media->getOriginal()?->get(self::GPS_FIELD)->first();
        return !$before || !$this->sameSpot($before, $gps);
    }

    // Was Location changed by hand on the form? Then it is looked up again: the
    // place always follows the photo's GPS, never a manual edit.
    private function placeEdited(MediaInterface $media): bool
    {
        // != and not !==: the form gives the ID as text, the database may give a number.
        return $media->get(self::FIELD_NAME)->target_id
            != $media->getOriginal()?->get(self::FIELD_NAME)->target_id;
    }

    // Floats are compared with a tolerance (about 1 cm), never with ===: tiny
    // rounding differences would otherwise count as a change on every save.
    private function sameSpot(object $item, array $gps): bool
    {
        return abs((float) $item->lat - $gps['lat']) < 1e-7 && abs((float) $item->lon - $gps['lon']) < 1e-7;
    }
    // #endregion

    // findOrCreateTerm() — look up a term by name + parent, create it when missing
    // Name AND parent together, so Hengelo (Overijssel) and Hengelo (Gelderland)
    // stay two separate terms. In Regio, unless another list is given. Returns the term ID.

    private function findOrCreateTerm(string $name, int $parentId, string $vocabulary = self::VOCABULARY): int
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
            'vid' => $vocabulary,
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
            'vid' => $vocabulary,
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

        // No GPS in the file: Lightroom wins, so remove any old coordinates.
        $gps = $this->readGps($path);
        if ($gps === null) {
            if (!$media->get(self::GPS_FIELD)->isEmpty()) {
                $media->set(self::GPS_FIELD, NULL);
                $this->messenger->addStatus('GPS removed for ' . $media->label());
            }
            return;
        }

        // Only touch the field if the coordinates actually moved.
        $item = $media->get(self::GPS_FIELD)->first();
        if ($item && $this->sameSpot($item, $gps)) {
            return;
        }

        // Stored as WKT POINT, longitude first.
        // %F always writes a dot as decimal separator, whatever the locale.
        $media->set(self::GPS_FIELD, sprintf('POINT(%.7F %.7F)', $gps['lon'], $gps['lat']));
    }

    // #region readGps() — the EXIF GPS as decimal degrees, or null when the file has none
    // Used by fillLocation() and fillGps().
    // 'GPS' = only read when the file has a GPS section; true = sub-arrays per
    // section, so the values are under $exif['GPS'][...].
    private function readGps(string $path): ?array
    {
        $exif = @exif_read_data($path, 'GPS', true);
        if (empty($exif['GPS']['GPSLatitude']) || empty($exif['GPS']['GPSLongitude'])) {
            return null;
        }
        return [
            'lat' => $this->gpsToDecimal($exif['GPS']['GPSLatitude'], $exif['GPS']['GPSLatitudeRef'] ?? 'N'),
            'lon' => $this->gpsToDecimal($exif['GPS']['GPSLongitude'], $exif['GPS']['GPSLongitudeRef'] ?? 'E'),
        ];
    }
    // #endregion
    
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

        // Only now, so it sees the title that was just read from the file.
        $this->fillAlt($media);
    }

    // #region fillAlt() — the alt text follows Lightroom's title
    // For visitors with a screen reader. Three texts count as filled in by the
    // import and may be replaced: nothing, the file name, and the title as it
    // was at the last save. Anything else was written by hand and stays.
    private function fillAlt(MediaInterface $media): void
    {
        if (!$media->hasField('field_title')) {
            return;
        }
        $image = $media->get('field_media_image')->first();
        $alt = trim((string) $image->alt);
        // getOriginal() = the photo as it is in the database now; NULL for a new one.
        $oldTitle = trim((string) $media->getOriginal()?->get('field_title')->value);
        if (!in_array($alt, ['', $media->getName(), $oldTitle], true)) {
            return;
        }

        // No title in Lightroom: the file name, because the form requires a text.
        $new = trim((string) $media->get('field_title')->value) ?: $media->getName();
        if ($alt === $new) {
            return;
        }
        $image->set('alt', $new);
        // The small picture in the Media list has a copy of the alt text.
        $media->get('thumbnail')->first()?->set('alt', $new);
    }
    // #endregion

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
