<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media;

/**
 * The points on the map of a hike: start, parking, a sight, …
 * (document 18, part 11, pieces 4e and 4f; decided 27 December 2026).
 *
 * Stored as text (JSON) in field_route_points, written by the map on the edit
 * form (js/route-editor.js):
 *   [{"type":"parking","lat":52.19655,"lon":6.54977,"text":"Bij de kerk"}, …]
 */
final class RoutePoints
{
    // #region the rule
    public const FIELD = 'field_route_points';

    // key => label. The key is stored and never changes; visitors see the label.
    // The icon per key: js/route-tools.js; the colour: css/route-points.css.
    public const TYPES = [
        'start' => 'Start',
        'end' => 'Einde',
        'startend' => 'Start en einde',   // added 31 December 2026: a round walk's start
        'parking' => 'Parkeren',
        'sight' => 'Bezienswaardigheid',
        'food' => 'Horeca',
        'rest' => 'Rustpunt',
        'bench' => 'Bankje',          // added 30 December 2026
        'warning' => 'Let op',
    ];
    private const MAX_TEXT = 300;
    // #endregion

    // #region parse() — the stored text as a list; whatever isn't a proper point is left out
    /**
     * @return array<int, array{type: string, lat: float, lon: float, text: string}>
     *
     * @throws \JsonException
     *   The text isn't JSON at all.
     */
    public static function parse(string $json): array
    {
        if (trim($json) === '') {
            return [];
        }
        $points = [];
        foreach ((array) json_decode($json, TRUE, 8, JSON_THROW_ON_ERROR) as $point) {
            $type = is_array($point) ? ($point['type'] ?? NULL) : NULL;
            $lat = is_array($point) ? ($point['lat'] ?? NULL) : NULL;
            $lon = is_array($point) ? ($point['lon'] ?? NULL) : NULL;
            if (
                !is_string($type) || !isset(self::TYPES[$type])
                || !is_numeric($lat) || abs((float) $lat) > 90
                || !is_numeric($lon) || abs((float) $lon) > 180
            ) {
                continue;
            }
            $text = is_string($point['text'] ?? NULL) ? trim($point['text']) : '';
            $points[] = [
                'type' => $type,
                'lat' => round((float) $lat, 6),          // 6 decimals = about 10 cm
                'lon' => round((float) $lon, 6),
                'text' => mb_substr($text, 0, self::MAX_TEXT),
            ];
        }
        return $points;
    }
    // #endregion
}
