<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media;

use Drupal\taxonomy\TermInterface;

/**
 * The centre point of a plaats in Regio, for its marker on the map
 * (document 18, part 10, decided 25–26 December 2026).
 *
 * Stored on the plaats term in field_centroid (Middelpunt, a Geofield), looked
 * up once at the Kadaster. Used by the presave hook (a photo gets a plaats
 * without a centre yet) and by the Drush command landschapoost:centres (fill
 * the existing plaatsen, after a deploy).
 */
final class PlaceCentres
{
    // #region constants and constructor
    public const FIELD = 'field_centroid';

    // What fill() did — also what the Drush command prints.
    public const PRESENT = 'present';       // had a centre already: nothing asked
    public const FILLED = 'filled';         // looked up and stored (or, dry run: would be)
    public const NOT_FOUND = 'not found';   // the Kadaster knows no plaats by this name there
    public const SKIPPED = 'skipped';       // no field (code before config) or no province above it

    public function __construct(
        private readonly KadasterPlaceFinder $placeFinder,
    ) {}
    // #endregion

    // #region fill() — look up and store the centre, when the plaats has none
    /**
     * @param string|null $municipality
     *   The gemeente of a photo in this plaats (NULL: search by province).
     * @param bool $save
     *   FALSE for a dry run: ask the Kadaster, but change nothing.
     *
     * @return string
     *   One of the constants above.
     *
     * @throws \RuntimeException
     *   No usable answer from the Kadaster: the centre stays empty, a later
     *   save or the Drush command tries again.
     */
    public function fill(TermInterface $place, ?string $municipality, bool $save = TRUE): string
    {
        if (!$place->hasField(self::FIELD)) {
            return self::SKIPPED;
        }
        if (!$place->get(self::FIELD)->isEmpty()) {
            return self::PRESENT;
        }
        // A plaats hangs under its province (fillLocation()); a province itself has no parent.
        $province = $place->get('parent')->entity;
        if (!$province instanceof TermInterface) {
            return self::SKIPPED;
        }

        $centre = $this->placeFinder->centre($place->getName(), $municipality, $province->getName());
        if ($centre === NULL) {
            return self::NOT_FOUND;
        }

        if ($save) {
            // Stored as WKT POINT, longitude first — as field_gps on photos.
            // %F always writes a dot as decimal separator, whatever the locale.
            $place->set(self::FIELD, sprintf('POINT(%.7F %.7F)', $centre['longitude'], $centre['latitude']));
            $place->save();
        }
        return self::FILLED;
    }
    // #endregion
}
