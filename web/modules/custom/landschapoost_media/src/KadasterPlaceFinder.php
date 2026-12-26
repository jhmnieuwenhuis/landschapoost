<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Query;

/**
 * Asks the Kadaster's address service (PDOK Locatieserver) about places.
 *
 * - find():   the plaats for a GPS location — only the coordinates are sent,
 *             no photo, no name. Used by the presave hook (document 18, 9.7).
 * - centre(): the centre point of a plaats, for the map (document 18, part 10).
 */
final class KadasterPlaceFinder
{
    // The "reverse" search: coordinates in, places out, nearest first.
    private const URL = 'https://api.pdok.nl/bzk/locatieserver/search/v3_1/reverse';
    // The "free" search: a name in, places out (with their centre point).
    private const FREE_URL = 'https://api.pdok.nl/bzk/locatieserver/search/v3_1/free';

    public function __construct(
        private readonly ClientInterface $httpClient,   // Drupal's own web client
    ) {}

    /**
     * The plaats that contains this point, or NULL outside the Netherlands.
     *
     * @return array{place: string, municipality: string, province: string}|null
     *
     * @throws \RuntimeException
     *   When the Kadaster gives no usable answer. That is something else than
     *   "no plaats here": the caller then keeps the place it had.
     */
    public function find(float $latitude, float $longitude): ?array
    {
        // #region Ask the Kadaster
        // Short time limits, so an import never hangs on a slow service.
        try {
            $response = $this->httpClient->request('GET', self::URL, [
                'query' => [
                    'lat' => $latitude,
                    'lon' => $longitude,
                    'type' => 'woonplaats',
                    'rows' => 1,
                ],
                'connect_timeout' => 3,
                'timeout' => 5,
            ]);
            $data = json_decode((string) $response->getBody(), TRUE, 512, JSON_THROW_ON_ERROR);
        } catch (GuzzleException | \JsonException $e) {
            throw new \RuntimeException('No answer from the Kadaster: ' . $e->getMessage(), 0, $e);
        }
        // #endregion

        // #region Is the point inside this plaats?
        $docs = $data['response']['docs'] ?? NULL;
        if (!is_array($docs)) {
            throw new \RuntimeException('Unexpected answer from the Kadaster.');
        }
        if ($docs === []) {
            return NULL;
        }
        $nearest = $docs[0];
        if (!isset($nearest['weergavenaam'], $nearest['afstand'])) {
            throw new \RuntimeException('Unexpected answer from the Kadaster.');
        }
        // "afstand" is the distance in metres; 0 = the point is inside. Just
        // across the German border the nearest Dutch plaats is not the right one.
        if ((float) $nearest['afstand'] > 0.0) {
            return NULL;
        }
        // #endregion

        // #region Split "Den Ham, Twenterand, Overijssel"
        $parts = array_map('trim', explode(',', $nearest['weergavenaam']));
        if (count($parts) !== 3) {
            throw new \RuntimeException('Unexpected place name from the Kadaster: ' . $nearest['weergavenaam']);
        }
        [$place, $municipality, $province] = $parts;

        return [
            'place' => $place,
            'municipality' => $municipality,
            'province' => $province,
        ];
        // #endregion
    }

    /**
     * The centre point of a plaats, for its marker on the map.
     *
     * Searched by name, narrowed down to the gemeente — or, when the gemeente
     * isn't known (a place from Lightroom's City), to the province. Tested
     * 26 December 2026: Diepenheim + Hof van Twente → one plaats; Elst +
     * Overbetuwe → only the Elst in Gelderland, not "Elst Ut" in Rhenen.
     *
     * @return array{latitude: float, longitude: float}|null
     *   NULL when the Kadaster knows no plaats with exactly this name there.
     *
     * @throws \RuntimeException
     *   When the Kadaster gives no usable answer: the caller tries again later.
     */
    public function centre(string $place, ?string $municipality, string $province): ?array
    {
        // #region Ask the Kadaster
        // Two filters: only plaatsen (no streets or addresses), and only in this
        // gemeente or province. In quotes, because names can contain spaces.
        $area = ($municipality !== null && $municipality !== '')
            ? 'gemeentenaam:"' . $this->quote($municipality) . '"'
            : 'provincienaam:"' . $this->quote($province) . '"';
        try {
            $response = $this->httpClient->request('GET', self::FREE_URL, [
                // Query::build writes "fq" twice (fq=…&fq=…), as the service
                // expects; a plain array would become fq[0]=…&fq[1]=….
                'query' => Query::build([
                    'q' => $place,
                    'fq' => ['type:woonplaats', $area],
                    'fl' => 'woonplaatsnaam,centroide_ll',
                    'rows' => 5,
                ]),
                'connect_timeout' => 3,
                'timeout' => 5,
            ]);
            $data = json_decode((string) $response->getBody(), TRUE, 512, JSON_THROW_ON_ERROR);
        } catch (GuzzleException | \JsonException $e) {
            throw new \RuntimeException('No answer from the Kadaster: ' . $e->getMessage(), 0, $e);
        }
        // #endregion

        // #region The plaats with exactly this name, and its point
        $docs = $data['response']['docs'] ?? NULL;
        if (!is_array($docs)) {
            throw new \RuntimeException('Unexpected answer from the Kadaster.');
        }
        foreach ($docs as $doc) {
            // Only the exact name: the search also returns look-alikes.
            // centroide_ll is "POINT(longitude latitude)" — longitude first.
            if (($doc['woonplaatsnaam'] ?? '') === $place
                && preg_match('/^POINT\(([-\d.]+) ([-\d.]+)\)$/', (string) ($doc['centroide_ll'] ?? ''), $m)
            ) {
                return ['latitude' => (float) $m[2], 'longitude' => (float) $m[1]];
            }
        }
        return NULL;
        // #endregion
    }

    // A name inside "…" for the filter: a " or \ in it must not end the text.
    private function quote(string $text): string
    {
        return str_replace(['\\', '"'], ['\\\\', '\\"'], $text);
    }
}
