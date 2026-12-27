<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media;

/**
 * Makes a GPX file fit for the public (document 18, part 11, piece 4d2).
 *
 * A recorded walk holds the exact time of every point, the speed, and whatever
 * else the app adds. Decided 27 December 2026: visitors get the route only.
 *
 * It doesn't remove what we know of, it writes a new file with only what we
 * want: so another app's extras (heart rate, device) can't slip through.
 *   kept: the points of tracks and routes, their height; waypoints with name and text
 */
final class GpxCleaner
{
    // Also the mark of a cleaned file: it isn't done twice.
    private const CREATOR = 'landschapoost.nl';
    private const NAMESPACE = 'http://www.topografix.com/GPX/1/1';

    // #region clean() — the new file as text; NULL when there is nothing to do or no route in it
    /**
     * @param string $name
     *   The name inside the file: the title of the hike. An app's own name
     *   often holds the date and time.
     *
     * @throws \RuntimeException
     *   Not a readable GPX file.
     */
    public static function clean(string $gpx, string $name): ?string
    {
        $source = new \DOMDocument();
        $previous = libxml_use_internal_errors(TRUE);
        $readable = $gpx !== '' && $source->loadXML($gpx, LIBXML_NONET);   // never fetches anything
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$readable || $source->documentElement->localName !== 'gpx') {
            throw new \RuntimeException('not a readable GPX file');
        }
        if ($source->documentElement->getAttribute('creator') === self::CREATOR) {
            return NULL;                                  // cleaned before
        }

        $new = new \XMLWriter();
        $new->openMemory();
        $new->setIndent(TRUE);
        $new->startDocument('1.0', 'UTF-8');
        $new->startElement('gpx');
        $new->writeAttribute('version', '1.1');
        $new->writeAttribute('creator', self::CREATOR);
        $new->writeAttribute('xmlns', self::NAMESPACE);
        $new->startElement('metadata');
        $new->writeElement('name', $name);
        $new->endElement();

        // The order of GPX 1.1: waypoints, routes, tracks. '*' = any GPX version.
        foreach ($source->getElementsByTagNameNS('*', 'wpt') as $point) {
            self::point($new, 'wpt', $point, ['ele', 'name', 'desc']);
        }
        $points = 0;
        foreach ($source->getElementsByTagNameNS('*', 'rte') as $route) {
            $new->startElement('rte');
            $new->writeElement('name', $name);
            $points += self::points($new, 'rtept', $route);
            $new->endElement();
        }
        foreach ($source->getElementsByTagNameNS('*', 'trk') as $track) {
            $new->startElement('trk');
            $new->writeElement('name', $name);
            foreach ($track->getElementsByTagNameNS('*', 'trkseg') as $segment) {
                $new->startElement('trkseg');
                $points += self::points($new, 'trkpt', $segment);
                $new->endElement();
            }
            $new->endElement();
        }
        $new->endElement();
        $new->endDocument();

        if ($points === 0) {
            throw new \RuntimeException('no route in the file');
        }
        return $new->outputMemory();
    }
    // #endregion

    // #region points() and point() — one line, one point
    // Standing still gives the same point every second: written once, or the
    // number of copies would still tell how long the pause was.
    private static function points(\XMLWriter $new, string $tag, \DOMElement $line): int
    {
        $written = 0;
        $last = NULL;
        foreach ($line->getElementsByTagNameNS('*', $tag) as $point) {
            $place = $point->getAttribute('lat') . ' ' . $point->getAttribute('lon');
            if ($place !== $last && self::point($new, $tag, $point, ['ele'])) {
                $written++;
                $last = $place;
            }
        }
        return $written;
    }

    /**
     * @param string[] $keep  the parts of the point that stay
     */
    private static function point(\XMLWriter $new, string $tag, \DOMElement $point, array $keep): bool
    {
        $lat = $point->getAttribute('lat');
        $lon = $point->getAttribute('lon');
        if (!is_numeric($lat) || !is_numeric($lon)) {
            return FALSE;
        }
        $new->startElement($tag);
        $new->writeAttribute('lat', $lat);
        $new->writeAttribute('lon', $lon);
        foreach ($keep as $part) {
            $value = trim((string) $point->getElementsByTagNameNS('*', $part)->item(0)?->textContent);
            if ($value !== '' && ($part !== 'ele' || is_numeric($value))) {
                $new->writeElement($part, $value);
            }
        }
        $new->endElement();
        return TRUE;
    }
    // #endregion
}
